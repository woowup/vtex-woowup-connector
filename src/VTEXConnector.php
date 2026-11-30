<?php

namespace WoowUpConnectors;

use League\Pipeline\Pipeline;
use WoowUpConnectors\Exceptions\VTEXException;
use WoowUpConnectors\Exceptions\VTEXRequestException;
use Psr;
use WoowUpConnectors\Stages\VTEXConfig;
use WoowUpConnectors\Support\CommunicationOptIn;

class VTEXConnector
{
    const STATUS_INVOICED = 'invoiced';
    const CUSTOMER_TAG    = 'VTEX';

    const HOST_UNMASK          = 'http://conversationtracker.vtex.com.br/api/pvt/emailMapping';
    const PERSONALDATA_URL     = "/api/profile-system/pvt/profiles/{email}/personalData";
    const GIFTCARD_URL         = '/api/gift-card-system/pvt/giftCards';
    const GIFTCARDCREDIT_URL   = '/api/gift-card-system/pvt/giftCards/{cardId}/credit';
    const CHECK_CONNECTION_URL = '/api/oms/pvt/orders';

    const PRODUCTS_SEARCH_OFFSET = 0;
    const PRODUCTS_SEARCH_LIMIT  = 25;
    const UNMASK_RETRIES_LIMIT   = 5;
    const HISTORICAL_PRODUCTS_SEARCH_LIMIT =  500;
    const PRODUCTS_MAX_VALUE_FROM_PARAMETER = 2500;

    // Default sales channel for product searches. The authenticated Search API without `sc`
    // returns only the intersection of all channels (a cropped catalog), so we default to the
    // main channel (1) when the account does not set `products_sales_channel` in its config.
    const DEFAULT_PRODUCTS_SALES_CHANNEL = 1;

    const INVALID_VTEX_MAIL = 'ct.vtex.com.br';
    const DEFAULT_BRANCH_NAME = 'VTEX';

    const DEFAULT_FROM_DATE_DIFFERENCE = '-5 days';
    const DEFAULT_TO_DATE_DIFFERENCE = '+1 days';

    const VTEX_DATETIME_FORMAT = 'Y-m-d\TH:i:s.B\Z';

    const EMAIL_CONVERSATION_TRACKER_HOST = "http://conversationtracker.vtex.com.br";

    const PAYMENT_TYPES = [
        'TYPE_CREDIT' => 'credit',
        'TYPE_DEBIT'  => 'debit',
        'TYPE_OTHER'  => 'other',
        'TYPE_MP'     => 'mercadopago',
        'TYPE_TP'     => 'todopago',
        'TYPE_CASH'   => 'cash',
    ];

    const PAYMENT_SERVICES = [
        'SERVICE_MP'       => 'mercadopago',
        'SERVICE_TP'       => 'todopago',
        'SERVICE_VTEX'     => 'vtex',
        'SERVICE_CASH'     => 'Pago contra entrega',
        'SERVICE_COMMERCE' => 'Pago en Punto de Venta',
        'SERVICE_COUPON'   => 'Vale',
    ];

    const PAYMENT_BRANDS = [
        'CARD_MASTERCARD' => 'mastercard',
        'CARD_VISA'       => 'visa',
        'CARD_CABAL'      => 'cabal',
    ];

    const VTEX_CONFIG_REQUIRED = ['appName', 'appKey', 'appToken', 'storeUrl'];

    const ORDERS_QUERY_PARAMS = [
        'page'     => 0,
        'orderBy'  => 'creationDate,asc',
        'per_page' => 100,
    ];

    /**
     * Paging order for accounts with `orders_by_order_id` in their config. With creationDate, orders that share it
     * (marketplace orders split into -01/-02) can come back in a different order on each page request, so at a
     * page boundary one is repeated and the other never shows up; orderId is unique, so pages are stable. Each
     * window is still processed by creationDate: its orders are collected and sorted before being yielded.
     */
    const ORDERS_ORDER_BY_ORDER_ID = 'orderId,asc';

    const MAX_REQUEST_ATTEMPTS = 25;

    const COLLECTIONS_PAGE_SIZE = 50;

    const DEFAULT_SLEEP_SEC = 2;
    const MAX_SLEEP_SEC = 60;
    const TOO_MANY_REQUESTS_SLEEP_SEC = 60;
    const SCROLL_TOKEN_RESTART_LIMIT = 3;

    const DEFAULT_SALES_WINDOW = 3;
    const VTEX_PAGE_LIMIT = 30;

    private $_host;
    private $_appName;
    private $_appId;
    private $_appKey;
    private $_appToken;
    private $_status;
    private $_branchName;
    private $_storeUrl;
    private $_allowedSellers;
    private $_syncCategories;
    private $_salesChannel;
    private $_salesChannelId;
    private $_salesChannelList;
    private $_skipProductsSalesChannel = false;
    // Problems found resolving or using the products `sc`, keyed so each one is reported once per run.
    // The run still finishes with a cropped catalog; the caller decides whether to fail over them.
    private $_productsSalesChannelIssues = [];

    private $_categories;
    private $_collections = null;

    private $_httpClient;
    public $_logger;
    private $feature;
    private $features;

    private $accountConfig;


    public function __construct($vtexConfig, \GuzzleHttp\ClientInterface $httpClient, Psr\Log\LoggerInterface $logger, $features = null, $accountConfig = [])
    {
        try {
            $this->_logger = $logger;
            $this->checkVtexConfig($vtexConfig);

            $this->_host           = 'https://' . $vtexConfig['appName'] . '.vtexcommercestable.com.br';
            $this->_appKey         = $vtexConfig['appKey'];
            $this->_appId          = $vtexConfig['appId'];
            $this->_appToken       = $vtexConfig['appToken'];
            $this->_appName        = $vtexConfig['appName'];
            $this->_status         = isset($vtexConfig['status']) && $vtexConfig['status'] ? $vtexConfig['status'] : [self::STATUS_INVOICED];
            $this->_storeUrl       = $vtexConfig['storeUrl'];
            $this->_branchName     = isset($vtexConfig['branchName']) ? $vtexConfig['branchName'] : self::DEFAULT_BRANCH_NAME;
            $this->_allowedSellers = isset($vtexConfig['allowedSellers']) ? $vtexConfig['allowedSellers'] : null;
            $this->_syncCategories = isset($vtexConfig['syncCategories']) ? $vtexConfig['syncCategories'] : null;
            $this->_httpClient     = $httpClient;
            $this->features        = $features;
            $this->_salesChannel   = isset($vtexConfig['salesChannel']) ? $this->getSalesChannel($vtexConfig['salesChannel']) : null;
            // Raw backend sales channel id (before name conversion). Used as the products `sc`
            // fallback, since the catalog Search API expects the numeric channel id, not its name.
            $this->_salesChannelId = $vtexConfig['salesChannel'] ?? null;
            $this->accountConfig   = $accountConfig;
        } catch (\Exception $e) {
            $this->_logger->error("VTEX Service Error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Retrieves the name of the sales channel based on the given configuration value.
     *
     * If the configuration value is a valid integer, it fetches the list of sales channels
     * from the VTEX API and returns the corresponding name. If no match is found, it returns
     * the original configuration value.
     *
     * @param mixed $salesChannelFromConfig The sales channel ID or name from the configuration.
     *
     * @return string The sales channel name or the original configuration value if no match is found.
     */
    private function getSalesChannel($salesChannelFromConfig)
    {
        if (filter_var($salesChannelFromConfig, FILTER_VALIDATE_INT) !== false) {
            // Search for the matching sales channel by ID
            foreach ($this->getSalesChannelList() as $salesChannel) {
                if ($salesChannel['Id'] == $salesChannelFromConfig) {
                    return $salesChannel['Name'];
                }
            }
        }
        return $salesChannelFromConfig;
    }

    /**
     * Fetches the account's sales channel list once and caches it for the rest of the run.
     *
     * @return array list of sales channels ([{Id, Name, IsActive, ...}]); empty array on error
     */
    private function getSalesChannelList()
    {
        if ($this->_salesChannelList === null) {
            try {
                $response = $this->_get('/api/catalog_system/pvt/saleschannel/list');
                $this->_salesChannelList = json_decode($response->getBody(), true) ?: [];
            } catch (\Exception $e) {
                $this->_logger->error("VTEX Error retrieving sales channel list: " . $e->getMessage());
                $this->_salesChannelList = [];
            }
        }
        return $this->_salesChannelList;
    }

    /**
     * Resolves the backend integration sales channel ("cajita") to its numeric id, since the
     * field may hold either a numeric id (e.g. "4") or a channel name (e.g. "Main"), while the
     * catalog Search API expects the numeric id.
     *
     * @return int|null the numeric sales channel id, or null if unset/empty/unresolvable
     */
    private function resolveBackendSalesChannelId()
    {
        $raw = $this->_salesChannelId;
        if ($raw === null || $raw === '') {
            return null;
        }

        if (filter_var($raw, FILTER_VALIDATE_INT) > 0) {
            return (int) $raw;
        }

        // It's a name (e.g. "Main") -> look up its id in the sales channel list
        foreach ($this->getSalesChannelList() as $salesChannel) {
            if (isset($salesChannel['Name']) && strcasecmp($salesChannel['Name'], $raw) === 0) {
                return $salesChannel['Id'];
            }
        }

        return null;
    }

    /**
     * Resolves the sales channel id to use for product (catalog) searches, with priority:
     *   1. products_sales_channel from the account config (config/vtex.php).
     *   2. the backend integration sales channel ("cajita"), resolved to its numeric id
     *      (the field may hold either an id like "4" or a name like "Main").
     *   3. the default channel (1).
     *
     * The authenticated Search API without `sc` returns only the intersection of all channels
     * (a cropped catalog), so a channel is always resolved.
     *
     * @param string $context label used only for logging which search is resolving the channel
     * @return int|string the sales channel id to send as `sc`
     */
    private function resolveProductsSalesChannel($context)
    {
        $configuredSalesChannel = $this->accountConfig['products_sales_channel'] ?? null;
        if ($configuredSalesChannel !== null) {
            $this->_logger->info("Using configured sales channel: $configuredSalesChannel for $context");
            return $configuredSalesChannel;
        }

        $backendSalesChannelId = $this->resolveBackendSalesChannelId();
        if ($backendSalesChannelId !== null) {
            $this->_logger->info("No products_sales_channel configured, using backend sales channel: {$this->_salesChannelId} (id $backendSalesChannelId) for $context");
            return $backendSalesChannelId;
        }

        if ($this->_salesChannelId !== null && $this->_salesChannelId !== '') {
            // The backend has a channel but it doesn't resolve (a name not in /saleschannel/list, a
            // list like "Principal, Shipping Methods", or the list request failed): the default
            // channel may hold only part of the catalog.
            $reason = empty($this->getSalesChannelList())
                ? "the sales channel list could not be retrieved"
                : "it is not a channel id nor the name of a channel in /saleschannel/list";
            $this->addProductsSalesChannelIssue(
                'unresolved:' . $this->_salesChannelId,
                "Backend sales channel '{$this->_salesChannelId}' could not be resolved ($reason); products were searched with the default sales channel " . self::DEFAULT_PRODUCTS_SALES_CHANNEL
            );
            return self::DEFAULT_PRODUCTS_SALES_CHANNEL;
        }

        $this->_logger->info("No sales channel configured, using default: " . self::DEFAULT_PRODUCTS_SALES_CHANNEL . " for $context");
        return self::DEFAULT_PRODUCTS_SALES_CHANNEL;
    }

    /**
     * Records a problem with the products sales channel (once per key) and logs it as a warning.
     *
     * @param string $key     dedup key, so a search resolved many times in a run reports it once
     * @param string $message human readable description
     */
    private function addProductsSalesChannelIssue($key, $message)
    {
        if (isset($this->_productsSalesChannelIssues[$key])) {
            return;
        }
        $this->_productsSalesChannelIssues[$key] = $message;
        $this->_logger->warning($message);
    }

    /**
     * Problems found this run with the products sales channel: VTEX rejected the `sc` (the search
     * went on without it) or the backend channel could not be resolved (the default one was used).
     * In both cases the run ends normally but the catalog may be cropped.
     *
     * @return string[] one message per problem; empty when the channel was used as configured
     */
    public function getProductsSalesChannelIssues()
    {
        return array_values($this->_productsSalesChannelIssues);
    }

    /**
     * Runs a catalog products search, dropping the `sc` (sales channel) filter and retrying once
     * if VTEX rejects the resolved channel for this account.
     *
     * Some accounts (typically B2B tenants) reject the configured `sc` with HTTP 401
     * "sc N is not available for account ..." (or 400 "sc is inactive") even when the channel is
     * listed as active in /saleschannel/list, because the catalog host is bound to a different
     * channel. Failing the whole products run over this is worse than fetching the catalog without
     * the channel filter, so we drop `sc`, retry, and skip it for the rest of the run (the flag
     * avoids paying a double request on every category leaf once we know it's rejected).
     *
     * @param  array $params query params for /api/catalog_system/pub/products/search (may include 'sc')
     * @return \Psr\Http\Message\ResponseInterface
     */
    private function productsSearch(array $params)
    {
        if ($this->_skipProductsSalesChannel) {
            unset($params['sc']);
        }

        try {
            return $this->_get('/api/catalog_system/pub/products/search', $params);
        } catch (\Exception $e) {
            if (isset($params['sc']) && $this->isUnavailableSalesChannelError($e)) {
                $this->addProductsSalesChannelIssue(
                    'rejected:' . $params['sc'],
                    "VTEX rejected sales channel {$params['sc']} ({$e->getMessage()}); products were searched without sc for the rest of the run"
                );
                $this->_skipProductsSalesChannel = true;
                unset($params['sc']);
                return $this->_get('/api/catalog_system/pub/products/search', $params);
            }
            throw $e;
        }
    }

    /**
     * Tells whether an exception from a products search is VTEX rejecting the requested sales
     * channel (401 "sc N is not available ..." / 400 "sc is inactive"), as opposed to any other
     * request error.
     *
     * @param  \Exception $e exception thrown by the catalog request
     * @return bool true when the channel filter should be dropped and the search retried
     */
    private function isUnavailableSalesChannelError(\Exception $e)
    {
        $code = $e->getCode();
        if ($code !== 401 && $code !== 400) {
            return false;
        }

        $message = strtolower($e->getMessage());
        return strpos($message, 'sc') !== false
            && (strpos($message, 'not available') !== false || strpos($message, 'is inactive') !== false);
    }

    /**
     * Sets HTTP Client that fits ClientInterface
     * @param ClientInterface $httpClient [description]
     */
    public function setHttpClient(ClientInterface $httpClient)
    {
        $this->_httpClient = $httpClient;
    }

    /**
     * Sets Logger that fits LoggerInterface
     * @param LoggerInterface $logger [description]
     */
    public function setLogger(LoggerInterface $logger)
    {
        $this->_logger = $logger;
    }

    public function getAppName()
    {
        return $this->_appName;
    }

    public function getAppId()
    {
        return $this->_appId;
    }

    public function getBranchName()
    {
        return $this->_branchName;
    }

    public function getStoreUrl()
    {
        return $this->_storeUrl;
    }

    /**
     * Builds the store URL of a product from a catalog path ("/slug/p") or from a VTEX link on the
     * vtexcommercestable host, with a single slash between the store and the path whether or not the
     * backend store URL ends in "/". A link on any other host is returned as it comes.
     *
     * @param string $pathOrLink
     * @return string
     */
    public function getProductStoreUrl($pathOrLink)
    {
        $path = preg_replace('/https?:\/\/.*\.vtexcommercestable\.com\.br/si', '', $pathOrLink, -1, $replaced);
        if ($replaced === 0 && preg_match('/^https?:\/\//i', $pathOrLink)) {
            return $pathOrLink;
        }

        return rtrim($this->_storeUrl, '/') . '/' . ltrim($path, '/');
    }

    public function getSyncCategories()
    {
        return $this->_syncCategories;
    }

    public function getCategories()
    {
        return $this->_categories;
    }

    public function setFeature($feature)
    {
        $this->feature = (bool) $feature;
    }

    public function getFeature()
    {
        return $this->feature;
    }

    public function getFeatures()
    {
        return $this->features;
    }

    /**
     * Gets orders from VTEX's API and maps them to WoowUp's API format
     * @param  string  $fromDate      oldest order date format [TO-DO poner formato válido]
     * @return array   $orders         orders in WoowUp's API format
     */
    public function getOrders($fromDate = null, $toDate = null, $importing = false, $hours = null, $daysFrom = null)
    {
        if ($fromDate !== null) {
            $this->_logger->info("Starting date: " . $fromDate);
        } else {
            $this->_logger->info("No starting date specified");
        }

        list($fromDate, $toDate) = $this->getFromAndToDates($fromDate, $toDate, $daysFrom);

        $this->_logger->info("Searching for orders between dates: $fromDate - $toDate");

        $byOrderId = !empty($this->accountConfig['orders_by_order_id']);

        $params = array(
            'f_status' => join(',', $this->_status),
            'page'     => self::ORDERS_QUERY_PARAMS['page'],
            'per_page' => self::ORDERS_QUERY_PARAMS['per_page'],
            'orderBy'  => $byOrderId ? self::ORDERS_ORDER_BY_ORDER_ID : self::ORDERS_QUERY_PARAMS['orderBy'],
        );

        $salesWindow = $hours ?? self::DEFAULT_SALES_WINDOW;

        $toDate      = date('c', strtotime($toDate));
        $fromDate    = date('c', strtotime($fromDate));
        $intervalSec = 3600 * $salesWindow;

        if ($this->_salesChannel) {
            $params += ['f_salesChannel' => $this->_salesChannel];
        }

        $this->populateCategories();

        while ($fromDate <= $toDate) {
            $timeStamp = strtotime($fromDate);

            $dateFilter = $this->getDateFilter($timeStamp, $intervalSec);

            $this->_logger->info("Dates " . $dateFilter);

            $params['f_creationDate'] = $dateFilter;
            $params['page']           = self::ORDERS_QUERY_PARAMS['page'];
            $windowOrders             = [];

            do {
                $params['page']++;
                $this->_logger->info("Page " . $params['page']);

                $response = $this->_get('/api/oms/pvt/orders/', $params);

                $this->ensureIsStatusOk($response);

                $response    = json_decode($response->getBody());
                $totalOrders = $response->paging->total;

                while ($response->paging->pages > self::VTEX_PAGE_LIMIT) {
                    $this->_logger->info("Current page limit is " . self::VTEX_PAGE_LIMIT . ". Halving interval...");
                    $intervalSec = floor($intervalSec / 2);
                    $params['f_creationDate'] = $this->getDateFilter($timeStamp, $intervalSec);
                    $this->_logger->info("Dates " . $params['f_creationDate']);
                    $response = $this->_get('/api/oms/pvt/orders/', $params);
                    $this->ensureIsStatusOK($response);
                    $response    = json_decode($response->getBody());

                    $totalOrders = $response->paging->total;
                }

                foreach ($response->list as $vtexOrder) {
                    if ($byOrderId) {
                        $windowOrders[] = [(string) ($vtexOrder->creationDate ?? ''), $vtexOrder->orderId];
                        continue;
                    }
                    yield $vtexOrder->orderId;
                }

            } while (($params['page'] * $params['per_page']) < $totalOrders);

            sort($windowOrders);
            foreach ($windowOrders as $windowOrder) {
                yield $windowOrder[1];
            }

            $fromDate = date('c', $timeStamp + $intervalSec);
            $intervalSec = 3600 * $salesWindow;
        }
    }

    public function countOrders($fromDate, $toDate, $daysFrom)
    {
        list($fromDate, $toDate) = $this->getFromAndToDates($fromDate, $toDate, $daysFrom);
        $toDate      = date(self::VTEX_DATETIME_FORMAT, strtotime($toDate));
        $fromDate    = date(self::VTEX_DATETIME_FORMAT, strtotime($fromDate));

        $params = [
            'f_status' => join(',', $this->_status),
            'f_creationDate' => "creationDate:[{$fromDate} TO {$toDate}]",
        ];

        if ($this->_salesChannel) {
            $params += ['f_salesChannel' => $this->_salesChannel];
        }

        $response = $this->_get('/api/oms/pvt/orders/', $params);
        $this->ensureIsStatusOk($response);
        $response = json_decode($response->getBody());

        return $response->stats->stats->totalItems->Count;
    }

    /**
     * Gets products from VTEX's API and maps them to WoowUp's API format
     * @return array   $products      products in WoowUp's API format
     */
    public function getProducts()
    {
        $offset = self::PRODUCTS_SEARCH_OFFSET;
        $limit  = self::PRODUCTS_SEARCH_LIMIT;

        $categoryTree = $this->getCategoryTree();

        $this->populateCategories();

        $totalProductsRetrieved = 0;

        $salesChannel = $this->resolveProductsSalesChannel('products search');

        $this->_logger->info("Getting category leaves");
        $categoryLeaves = $this->getCategoryLeaves(['children' => $categoryTree, 'id' => '']);

        foreach ($categoryLeaves as $leaf) {
            do {
                $this->_logger->info("Getting products from $offset to " . ($offset + $limit - 1) . "... with category " . $leaf['name'] . " and path " . $leaf['path']);

                $params = ['_from' => $offset, '_to' => $offset + $limit - 1, 'fq' => 'C:' . $leaf['path']];
                if ($salesChannel) {
                    $params['sc'] = $salesChannel;
                }
                $response = $this->productsSearch($params);

                if (($response->getStatusCode() !== 200) && ($response->getStatusCode() !== 206)) {
                    throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
                }

                $this->_logger->info("Success!");

                $total = explode('/', $response->getHeader('resources')[0])[1];
                $vtexProducts = json_decode($response->getBody());

                foreach ($vtexProducts as $vtexBaseProduct) {
                    yield $vtexBaseProduct;
                }

                $offset += $limit;
            } while ((($limit + $offset) < $total) && ($offset < self::PRODUCTS_MAX_VALUE_FROM_PARAMETER));
            $this->_logger->info("Getting products from $offset to " . ($offset + $limit - 1) . "... with category " . $leaf['name'] . " and path " . $leaf['path']);

            $params = ['_from' => $offset, '_to' => $offset + $limit-1, 'fq' => 'C:' . $leaf['path']];
            if ($salesChannel) {
                $params['sc'] = $salesChannel;
            }
            $response = $this->productsSearch($params);

            if (($response->getStatusCode() !== 200) && ($response->getStatusCode() !== 206)) {
                throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
            }

            $vtexProducts = json_decode($response->getBody());

            foreach ($vtexProducts as $vtexBaseProduct) {
                yield $vtexBaseProduct;
            }

            $offset = self::PRODUCTS_SEARCH_OFFSET;
        }

        $this->_logger->info("Done! Total products retrieved " . $totalProductsRetrieved);
    }

    /**
     * Gets historical products from VTEX's API and maps them to WoowUp's API format
     * This method includes VTEX's hidden products and VTEX's inactive products
     * @return array   $products      products in WoowUp's API format
     */
    public function getHistoricalProducts()
    {
        $skuIdList = $this->getSkuIdList();

        foreach ($skuIdList as $skuId) {
            $vtexProduct = $this->getHistoricalSingleProduct($skuId);
            yield $vtexProduct;
        }
    }

    public function getSingleProduct($skuId, $productId)
    {
        try {
            $this->populateCategories();

            $params = ['fq' => "skuId:$skuId"];
            $salesChannel = $this->resolveProductsSalesChannel('single product search');
            if ($salesChannel) {
                $params['sc'] = $salesChannel;
            }
            $response = $this->productsSearch($params);

            if ($response->getStatusCode() !== 200) {
                throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
            }

            $vtexProducts = json_decode($response->getBody());

            if (!is_array($vtexProducts)) {
                // Not a search result: never read it as "the SKU is gone".
                $this->_logger->info("Product with SkuId: " . strval($skuId) . ": unexpected public search response, left unchanged");
                return;
            }

            if (empty($vtexProducts)) {
                $searchedChannel = $this->_skipProductsSalesChannel ? null : ($params['sc'] ?? null);
                $vtexProducts = $this->getProductsMissingFromSearch($skuId, $productId, $searchedChannel);
            }

            foreach ($vtexProducts as $vtexBaseProduct) {
                yield $vtexBaseProduct;
            }
        } catch (\Exception $e) {
            $this->_logger->info("Product with SkuId: " . strval($skuId) . " not found");
        }
    }

    /**
     * What to upload for a SKU the webhook notified but the public search no longer returns. The
     * public search leaves out inactive SKUs, SKUs without stock and SKUs outside the sales channel,
     * so in WoowUp it is no longer for sale and goes up with stock 0, marked with isInactive for the
     * mapper. Only an empty, successful search gets here.
     *
     * - Child products accounts: the SKU is the WoowUp product, its RefId comes from the private API.
     * - Accounts in DOWNLOAD_INACTIVE_PRODUCTS (parent products): the whole product goes to stock 0,
     *   but only when the product itself is gone from the search too (no other SKU still for sale).
     * - Other parent products accounts: left unchanged, the product's other SKUs may still be for sale.
     *
     * @param  int|string  $skuId         VTEX SKU id from the webhook
     * @param  int|string  $productId     VTEX product id from the webhook
     * @param  string|null $searchedChannel sales channel the SKU search used
     * @return array products for the map stage, empty when nothing is uploaded
     */
    protected function getProductsMissingFromSearch($skuId, $productId, $searchedChannel)
    {
        $notInSearch = "SKU $skuId is not in the public search" . ($searchedChannel ? " (sc=$searchedChannel)" : "");

        if (VTEXConfig::mapsChildProducts($this->_appId)) {
            $vtexSku = $this->getHistoricalSingleProduct($skuId);
            $refId = $vtexSku->AlternateIds->RefId ?? null;

            if (empty($refId)) {
                $this->_logger->info("$notInSearch and has no RefId in the catalog; left unchanged");
                return [];
            }

            $isActive = isset($vtexSku->IsActive) ? ($vtexSku->IsActive ? 'true' : 'false') : 'unknown';
            $this->_logger->info("$notInSearch (RefId $refId, IsActive=$isActive); uploading it with stock 0");

            return [(object) ['isInactive' => true, 'RefId' => $refId]];
        }

        if (VTEXConfig::downloadInactiveProducts($this->_appId)) {
            // The whole product goes to stock 0, so first check that none of its SKUs is still for sale.
            $params = ['fq' => "productId:$productId"];
            if ($searchedChannel) {
                $params['sc'] = $searchedChannel;
            }
            $productResponse = $this->productsSearch($params);
            $productInSearch = $productResponse->getStatusCode() === 200 ? json_decode($productResponse->getBody()) : null;

            if (!is_array($productInSearch) || !empty($productInSearch)) {
                $reason = is_array($productInSearch) ? "product $productId is still for sale through other SKUs" : "unexpected search response for product $productId";
                $this->_logger->info("$notInSearch; left unchanged ($reason)");
                return [];
            }

            $vtexProduct = $this->getProductByProductId($productId);

            if (empty($vtexProduct) || empty($vtexProduct->RefId)) {
                $this->_logger->info("$notInSearch and product $productId has no RefId in the catalog; left unchanged");
                return [];
            }

            $this->_logger->info("$notInSearch and neither is product $productId; uploading it (RefId {$vtexProduct->RefId}) with stock 0");
            $vtexProduct->isInactive = true;

            return [$vtexProduct];
        }

        $this->_logger->info("$notInSearch; left unchanged (account maps parent products, its other SKUs may still be for sale)");
        return [];
    }

    protected function getSkuIdList()
    {
        // Historical SKU list intentionally does NOT use resolveProductsSalesChannel(): it only
        // filters by channel when the account has an explicit products_sales_channel in config,
        // otherwise it keeps pulling every SKU (all channels), as before. Narrowing the historical
        // load to a single resolved/default channel is pending review (see PR discussion).
        $salesChannel = $this->accountConfig['products_sales_channel'] ?? null;

        $endpoint = $salesChannel
            ? '/api/catalog_system/pvt/sku/stockkeepingunitidsbysaleschannel'
            : '/api/catalog_system/pvt/sku/stockkeepingunitids';

        if ($salesChannel) {
            $this->_logger->info("Filtering historical products by sales channel: $salesChannel");
        }

        $skuIdList = [];

        $params = [
            'page' => self::PRODUCTS_SEARCH_OFFSET,
            'pagesize' => self::HISTORICAL_PRODUCTS_SEARCH_LIMIT
        ];

        if ($salesChannel) {
            $params['sc'] = $salesChannel;
        }

        do {
            $params['page']++;

            $response = $this->_get($endpoint, $params);
            if ($response->getStatusCode() !== 200) {
                throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
            }

            $vtexSkuIds = json_decode($response->getBody());

            $skuIdList = array_merge($skuIdList, $vtexSkuIds ?? []);

        } while (!empty($vtexSkuIds));

        return $skuIdList;
    }

    public function searchItemStock($vtexItemId)
    {
        $this->_logger->info("Searching stock for item Id " . $vtexItemId . "... ");
        try {
            $response = $this->_get('/api/logistics/pvt/inventory/skus/' . $vtexItemId);
            $this->_logger->info("Success!");
            $stockBalance = json_decode($response->getBody());
            $stock = 0;
            foreach ($stockBalance->balance as $warehouse) {
                $stock += $warehouse->totalQuantity;
            }
            return $stock;
        } catch (\Exception $e) {
            $this->_logger->info("Not found stock for item Id $vtexItemId - Message: {$e->getMessage()}");
            return false;
        }
    }

    public function getCustomerFromId($id)
    {
        $params = [
            '_fields' => '_all',
            'userId' => $id
        ];
        try {
            $response = $this->_get('/api/dataentities/CL/search', $params);
        }catch (\Exception $error){
            $this->_logger->info("Error to getting client info!");
            return null;
        }
        $this->_logger->info("Success to getting client info!");
        $customer = json_decode($response->getBody());
        if (empty($customer)) {
            $this->_logger->info("Client with empty info!");
            return null;
        }
        return $customer[0];
    }

    public function getSubscription($fromDate)
    {
        $page = 0;
        $params = [
            'size' => 100,
        ];
        if ($fromDate) {
            $this->_logger->info("Getting subscriptions from $fromDate");
            $params['nextPurchaseDate'] = $fromDate;
        }
        do {
            $page++;
            $this->_logger->info("Subscriptions page: " . $page);
            $params['page'] = $page;
            $response = $this->_get('/api/rns/pub/subscriptions', $params);
            $this->_logger->info("Success!");
            foreach (json_decode($response->getBody()) as $subscription) {
                yield $subscription;
            }
            $totalCustomers = $response->getHeader('X-Total-Count')[0];
        } while (((100 * $page) < $totalCustomers) && !empty(json_decode($response->getBody())));
    }

    /**
     * Customer's newsletter opt-in, looked up by email in Master Data.
     *
     * Returns true/false when the profile exists and carries the field, and **null when it could
     * not be determined** (no profile, the field is absent or empty, or the request failed). The
     * null is information, not an error: the caller decides what "unknown" means, and must not
     * confuse it with a "no".
     *
     * Filters by passing the field as a query param, like getCustomerFromId() does with userId:
     * `_where` over private fields answers 403 "Cannot filter by private fields".
     *
     * @param  string $email
     * @return bool|null
     */
    public function getNewsletterOptInByEmail($email): ?bool
    {
        if (empty($email)) {
            return null;
        }

        try {
            $response = $this->_get('/api/dataentities/CL/search', [
                '_fields' => 'email,isNewsletterOptIn',
                'email'   => $email,
            ]);
        } catch (\Exception $e) {
            $this->_logger->info("Error getting newsletter opt-in for $email: " . $e->getMessage());
            return null;
        }

        $documents = json_decode($response->getBody(), true);

        // Mismo normalizador que el resto: este método lee la entidad `CL`, la misma que llega
        // serializada en el mensaje del carrito, así que el cast crudo tenía acá el bug contra el
        // que advierte el docblock de `VTEXWoowUpCartMapper::resolveOptIn()`.
        return CommunicationOptIn::normalize($documents[0]['isNewsletterOptIn'] ?? null);
    }

    public function getCustomers($fromDate = null, $toDate = null, $dataEntity = "CL", $dateField = 'updatedIn', $startPage = 1)
    {
        if($toDate === null){
            $toDate = date('Y-m-d', strtotime('+1 days'));
        }

        $startPage = max(1, (int) $startPage);

        $this->_logger->info("Getting customers by $dateField from $fromDate to $toDate and dataEntity $dataEntity" . ($startPage > 1 ? " (starting from page $startPage)" : ""));

        // Master Data evaluates date comparisons at day granularity and strictly:
        // a profile created at 2026-05-26T20:05Z does NOT match createdIn>2026-05-26.
        // Shift the lower bound back one day so $fromDate is inclusive; otherwise
        // profiles created/updated on $fromDate itself are silently skipped.
        $exclusiveFrom = date('Y-m-d', strtotime($fromDate . ' -1 day'));

        if ($dateField === 'createdIn') {
            $where = "(createdIn<$toDate) AND (createdIn>$exclusiveFrom)";
        } else {
            $where = "((updatedIn<$toDate) AND (updatedIn>$exclusiveFrom)) OR ((updatedIn is null) AND (createdIn<$toDate) AND (createdIn>$exclusiveFrom))";
        }

        $params = [
            '_fields' => 'id',
            '_where' => $where,
        ];
        $limit          = 100;
        $page           = 0;
        $totalCustomers = 0;

        // The VTEX scroll API is cursor-based: REST-Range offset is ignored on a fresh
        // session. To honor startPage, we consume pages 1..startPage-1 silently (no yield)
        // so the token advances to the correct position before we start processing.
        $requestHeaders = ['REST-Range' => 'resources=0-' . ($limit - 1)];

        if ($startPage > 1) {
            $this->_logger->info("Fast-forwarding scroll cursor to page $startPage (skipping " . ($startPage - 1) . " pages silently)");
            for ($warmup = 1; $warmup < $startPage; $warmup++) {
                $page++;
                $response = $this->_getCustomersWithRetry('/api/dataentities/' . $dataEntity . '/scroll', $params, $requestHeaders, $page);
                if ($response->getStatusCode() !== 200) {
                    throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
                }
                $totalHeader = $response->getHeader('REST-Content-Total');
                if (!empty($totalHeader)) {
                    $totalCustomers = (int) $totalHeader[0];
                }
                $tokenHeader = $response->getHeader('X-VTEX-MD-TOKEN');
                if (!empty($tokenHeader)) {
                    $params['_token'] = $tokenHeader[0];
                } else {
                    unset($params['_token']);
                }
                $this->_logger->info("Fast-forward: skipped page $warmup / " . ceil($totalCustomers / $limit));
                if (empty(json_decode($response->getBody()))) {
                    return;
                }
            }
            $this->_logger->info("Cursor ready at page $startPage. Total customers: $totalCustomers — Total pages: " . ceil($totalCustomers / $limit));
        }

        // Global counter across all pages — does NOT reset after a successful recovery.
        // In long scrolls (thousands of pages) where token expiry is sporadic, this means
        // SCROLL_TOKEN_RESTART_LIMIT failures total (not per page) will abort the run.
        // Raise SCROLL_TOKEN_RESTART_LIMIT if recurring expiries are observed in practice.
        $tokenRestarts = 0;

        do {
            $page++;
            $this->_logger->info("Offset: " . (($page - 1) * $limit) . ", Limit: " . $limit . ", Page: " . $page);

            $fetched = false;
            while (!$fetched) {
                try {
                    $response = $this->_getCustomersWithRetry('/api/dataentities/' . $dataEntity . '/scroll', $params, $requestHeaders, $page);
                    $fetched = true;
                } catch (VTEXRequestException $e) {
                    if ($e->getCode() === 400
                        && strpos($e->getMessage(), 'Operation not found for this token') !== false
                        && $tokenRestarts < self::SCROLL_TOKEN_RESTART_LIMIT
                    ) {
                        $tokenRestarts++;
                        $this->_logger->error("VTEX scroll token expired on page $page (restart $tokenRestarts/" . self::SCROLL_TOKEN_RESTART_LIMIT . "), fast-forwarding to refresh cursor...");
                        unset($params['_token']);
                        try {
                            for ($warmup = 1; $warmup < $page; $warmup++) {
                                $warmupResponse = $this->_getCustomersWithRetry('/api/dataentities/' . $dataEntity . '/scroll', $params, $requestHeaders, $warmup);
                                $warmupToken = $warmupResponse->getHeader('X-VTEX-MD-TOKEN');
                                if (!empty($warmupToken)) {
                                    $params['_token'] = $warmupToken[0];
                                } else {
                                    unset($params['_token']);
                                }
                                $this->_logger->error("Token refresh fast-forward: page $warmup / " . ($page - 1));
                            }
                            $this->_logger->error("Token refreshed, retrying page $page");
                        } catch (\Exception $warmupEx) {
                            $this->_logger->error("Token refresh fast-forward failed on warmup: " . $warmupEx->getMessage() . ". Aborting restart.");
                            throw $e;
                        }
                    } else {
                        throw $e;
                    }
                }
            }

            if ($response->getStatusCode() !== 200) {
                throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
            }

            $this->_logger->info("Success!");
            $totalHeader = $response->getHeader('REST-Content-Total');
            if (empty($totalHeader)) {
                $this->_logger->warning("Missing REST-Content-Total header in scroll response (page $page)");
                $totalCustomers = 0;
            } else {
                $totalCustomers = (int) $totalHeader[0];
            }
            if ($page === $startPage) {
                $this->_logger->info("Total customers: $totalCustomers — Total pages: " . ceil($totalCustomers / $limit));
            }
            $tokenHeader = $response->getHeader('X-VTEX-MD-TOKEN');
            if (!empty($tokenHeader)) {
                $params['_token'] = $tokenHeader[0];
            } else {
                unset($params['_token']);
            }
            yield json_decode($response->getBody());
        } while ((($limit * $page) < $totalCustomers) && !empty(json_decode($response->getBody())));
    }

    public function getAddress($userId)
    {
        $this->_logger->info("Getting address for user: $userId");
        $params = [
            'userId' => $userId,
            '_fields' => '_all',
        ];

        $response = $this->_get('/api/dataentities/AD/search', $params);
        if ($response->getStatusCode() !== 200) {
            throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
        }

        $this->_logger->info("Success!");
        $address = json_decode($response->getBody());

        if (is_array($address) && !empty($address)) {
            return array_pop($address);
        } else {
            throw new VTEXException("No address found");
        }
    }

    /**
     * Finds an order in VTEX's API by order id
     * @param  [type] $vtexOrderId [description]
     * @return [type]              [description]
     */
    public function downloadOrder($vtexOrderId)
    {
        $this->_logger->info("Getting order " . $vtexOrderId . "... ");
        $response = $this->_get('/api/oms/pvt/orders/' . $vtexOrderId);

        if ($response->getStatusCode() === 200) {
            $this->_logger->info("Success!");
            return json_decode($response->getBody());
        } else {
            throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
        }
    }

    public function downloadCustomer($vtexCustomerId, $dataEntity)
    {
        $this->_logger->info("Getting customer " . $vtexCustomerId . "... ");

        $params = [
            '_fields' => '_all',
        ];

        $response = $this->_get('/api/dataentities/'. $dataEntity . '/documents/' . $vtexCustomerId, $params);

        if ($response->getStatusCode() === 200) {
            $this->_logger->info("Success!");
            return json_decode($response->getBody());
        } else {
            throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
        }
    }

    /**
     * Get's VTEX variations for an item and returns them in WoowUp's format
     * @param  [type] $vtexItem [description]
     * @return [type]           [description]
     */
    public function getVariations($vtexProductId)
    {
        $this->_logger->info("Getting variations");
        try {
            $response = $this->_get('/api/catalog_system/pub/products/variations/' . $vtexProductId, []);

            if ($response->getStatusCode() === 200) {
                return json_decode($response->getBody());
            }
        } catch (\Exception $e) {
            $this->_logger->error("Error getting variations: " . $e->getMessage());
        }

        return [];
    }

    /**
     * Normalizes an imageUrl
     * @param  [type] $imageUrl [description]
     * @return [type]           [description]
     */
    public function normalizeResizedImageUrl($imageUrl)
    {
        // Le saco los parametros de resize de imagen que son los digitos despues del id.
        $regex = '/([\S]+vteximg\.com\.br\/arquivos\/ids\/\d+)\-\d+\-\d+(\/[\S]+)/';
        return preg_replace($regex, '$1$2', $imageUrl);
    }

    /**
     * Finds a product in VTEX's API by product Id
     * @param  [type] $productId [description]
     * @return [type]            [description]
     */
    public function getProductByProductId($productId)
    {
        $response = $this->_get('/api/catalog_system/pvt/products/ProductGet/' . $productId);

        if ($response->getStatusCode() === 200) {
            return json_decode($response->getBody());
        } else {
            throw new VTEXRequestException($response->getReasonPhrase(), $response->getStatusCode());
        }
    }

    /**
     * Unmasks an email from a VTEX order's alias
     * @param  [type] $alias [description]
     * @return [type]        [description]
     */
    public function unmaskEmail($alias) {
        if (!str_contains($alias, self::INVALID_VTEX_MAIL)) {
            $this->_logger->info("$alias is already valid, no need to unmask.");
            return $alias;
        }

        $this->_logger->info("Converting $alias...");
        return $this->_unmaskEmail($alias, 0);
    }

    /**
     * Unmasks an email from a VTEX order's alias
     * @param  [type] $alias [description]
     * @return [type]        [description]
     */
    protected function _unmaskEmail($alias, $numberOfTries)
    {
        if ($numberOfTries > self::UNMASK_RETRIES_LIMIT) {
            $this->_logger->error("Error while unmasking email, max number of tries exceeded");
            $this->_host = 'https://' . $this->_appName . '.vtexcommercestable.com.br';
            return $alias;
        }
        try {
            $this->_host = 'http://conversationtracker.vtex.com.br';

            $params = [
                'an'    => $this->_appName,
                'alias' => $alias,
            ];

            $response = $this->_get('/api/pvt/emailMapping', $params);

            $this->_host = 'https://' . $this->_appName . '.vtexcommercestable.com.br';

            $response = json_decode($response->getBody(), true);

            if (!isset($response['email'])) {
                return $alias;
            }

            if (str_contains($response['email'], self::INVALID_VTEX_MAIL)) {
                return $this->_unmaskEmail($response['email'], $numberOfTries + 1);
            }

            $response = $response['email'];
            $this->_logger->info("Success! Got " . $response . " on attempt number: " . ($numberOfTries + 1));

            return $response;
        } catch (\Exception $e) {
            if ($numberOfTries < self::UNMASK_RETRIES_LIMIT) {
                return $this->_unmaskEmail($alias, $numberOfTries + 1);
            }
            $this->_host = 'https://' . $this->_appName . '.vtexcommercestable.com.br';
            $this->_logger->error("Error at request attempt " . $e->getMessage());
            return $alias;
        }
    }

    public function searchItemPrices($vtexItemId)
    {
        $this->_logger->info("Searching price for item Id " . $vtexItemId . "... ");
        try {
            $response = $this->_get('/api/pricing/prices/' . $vtexItemId);
            $this->_logger->info("Success!");
            return json_decode($response->getBody());
        } catch (\Exception $e) {
            $this->_logger->info("Not found price for item Id $vtexItemId - Message: {$e->getMessage()}");
            return 0;
        }
    }

    public function getStockAndPriceFromSimulation($vtexItemId)
    {
        $this->_logger->info("Searching data for item Id " . $vtexItemId . "... ");
        try {
            $body = [
                "items" => array([
                    "id" => $vtexItemId,
                    "quantity" => 1,
                    "seller" => 1
                ]),
            ];
            $response = $this->_post("/api/checkout/pvt/orderForms/simulation", [], [], $body);
            $this->_logger->info("Success!");
            return json_decode($response->getBody());
        } catch (VTEXRequestException $e) {
            $this->_logger->info("Could not get price and stock info for item Id $vtexItemId - Message: {$e->getMessage()}");
            throw $e;
        } catch (\Exception $e) {
            $this->_logger->info("Internal error Could not get price and stock info for item Id $vtexItemId - Message: {$e->getMessage()}");
            return 0;
        }
    }

    /**
     * Checks minimum parameters to get connector running
     * @param  [type] $vtexConfig [description]
     * @return [type]             [description]
     */
    protected function checkVtexConfig($vtexConfig)
    {
        foreach (self::VTEX_CONFIG_REQUIRED as $parameter) {
            if (!isset($vtexConfig[$parameter])) {
                throw new \Exception("$parameter is missing", 1);
            }
        }

        return true;
    }

    protected function getCategoryLeaves($categoryTree, $parentPath = "")
    {
        $leaves = [];
        $parentPath .= $categoryTree['id'] . '/';

        if (isset($categoryTree['name'])) {
            $leaves[$categoryTree['id']] = ['id' => $categoryTree['id'], 'name' => $categoryTree['name'], 'path' => $parentPath];
        }

        if (isset($categoryTree['children']) && !empty($categoryTree['children'])) {
            // No es hoja
            foreach ($categoryTree['children'] as $childCategory) {
                $leaves += $this->getCategoryLeaves($childCategory, $parentPath);
            }
        } else {
            $leaves[$categoryTree['id']] = ['id' => $categoryTree['id'], 'name' => $categoryTree['name'], 'path' => $parentPath];
        }

        return $leaves;
    }

    /**
     * @param $timeStamp
     * @param $intervalSec
     * @return string
     */
    public function getDateFilter($timeStamp, $intervalSec): string
    {
        $from = date(self::VTEX_DATETIME_FORMAT, $timeStamp);
        $to = date(self::VTEX_DATETIME_FORMAT, $timeStamp + $intervalSec);
        return "creationDate:[{$from} TO {$to}]";
    }

    /**
     * @param $response
     * @return void
     * @throws \Exception
     */
    public function ensureIsStatusOK($response): void
    {
        if ($response->getStatusCode() !== 200) {
            throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
        }
    }

    public function getFromAndToDates($fromDate, $toDate, $daysFrom): array
    {
        if ($fromDate === null) {
            $dateFromTime = $daysFrom || $daysFrom == '0' ? strtotime("-$daysFrom days") : strtotime(self::DEFAULT_FROM_DATE_DIFFERENCE);
            $fromDate = date('Y-m-d', $dateFromTime);
        }

        if ($toDate === null) {
            $toDate = date('Y-m-d', strtotime(self::DEFAULT_TO_DATE_DIFFERENCE));
        }
        return [$fromDate, $toDate];
    }

    public function getHistoricalSingleProduct($skuId)
    {
        $this->_logger->info("Getting data from product with SkuId: " . strval($skuId));

        $response = $this->_get('/api/catalog_system/pvt/sku/stockkeepingunitbyid/' . strval($skuId));
        if ($response->getStatusCode() !== 200) {
            throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
        }

        $vtexProduct = json_decode($response->getBody());
        return $vtexProduct;
    }

    /**
     * Checks if seller is allowed
     * @param  object  $vtexOrder       VTEX order object
     * @param  array   $allowedSellers  array of allowed sellers
     * @return boolean $isAllowedSeller isAllowedSeller
     */
    protected function isAllowedSeller($vtexOrder, $allowedSellers)
    {
        if (!is_null($allowedSellers) && isset($vtexOrder->sellers) && (count($vtexOrder->sellers) > 0)) {
            foreach ($vtexOrder->sellers as $seller) {
                if (!in_array(strtolower($seller->name), $allowedSellers)) {
                    $this->_logger->info($seller->name . " is not a valid seller");
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Gets VTEX category tree and converts it to WoowUp's API category format
     * @return [type] [description]
     */
    protected function getCategoryTree()
    {
        $response = $this->_get('/api/catalog_system/pub/category/tree/10', []);

        if ($response->getStatusCode() === 200) {
            $categoryTree = [];

            $vtexCategories = json_decode($response->getBody());

            foreach ($vtexCategories as $vtexCategory) {
                $categoryTree[(string) $vtexCategory->id] = $this->getCategoryInfo($vtexCategory);
            }

            return $categoryTree;
        } else {
            throw new \Exception($response->getReasonPhrase(), $response->getStatusCode());
        }
    }

    /**
     * Flatterns a category tree
     * @param  [type] $categoryTree [description]
     * @param  array  $parentPath   [description]
     * @return [type]               [description]
     */
    protected function flatternCategoryTree($categoryTree, $parentPath = [])
    {
        $categories = [];

        foreach ($categoryTree as $categoryId => $category) {
            $categoryInfo = $category;

            unset($categoryInfo['children']);

            $categories[$categoryId] = array_merge($parentPath, array($categoryInfo));

            $childrenFlatCategories = $this->flatternCategoryTree($category['children'], $categories[$categoryId]);

            $categories = $categories + $childrenFlatCategories;
        }

        return $categories;
    }

    public function populateCategories(): void
    {
        if ($this->_syncCategories === true) {
            $this->_logger->info("Getting categories...");
            $categoryTree = $this->getCategoryTree();
            $this->_categories = $this->flatternCategoryTree($categoryTree);
            $this->_logger->info("Success!");
        } else {
            $this->_categories = [];
        }
    }

    /**
     * Gets category info: id, name, url and children (recursive strategy)
     * @param  [type] $vtexCategory [description]
     * @return [type]               [description]
     */
    protected function getCategoryInfo($vtexCategory)
    {
        $categoryInfo = [
            'id'       => (string) $vtexCategory->id,
            'name'     => $vtexCategory->name,
            'url'      => preg_replace('/https?:\/\/.*\.vtexcommercestable\.com\.br\//si', $this->getStoreUrl(), $vtexCategory->url),
            'children' => [],
        ];

        if (isset($vtexCategory->children) && !empty($vtexCategory->children)) {
            foreach ($vtexCategory->children as $childVtexCategory) {
                $categoryInfo['children'][(string) $childVtexCategory->id] = $this->getCategoryInfo($childVtexCategory);
            }
        }

        return $categoryInfo;
    }

    /**
     * Basic VTEX API request
     *
     * A transfer that breaks after the headers (e.g. cURL error 23) lands in the catch with a 2xx/3xx
     * response and a partial body, so the transport error is logged instead of the body. Raw error
     * bodies are cut to 500 chars to keep each log line small.
     *
     * @param  [type] $method      [description]
     * @param  [type] $endpoint    [description]
     * @param  array  $queryParams [description]
     * @return [type]              [description]
     */
    protected function _request($method, $endpoint, $queryParams = [], $headers = [], $json = [])
    {
        $attempts = 0;
        while ($attempts < self::MAX_REQUEST_ATTEMPTS) {
            try {
                $options = [
                    'headers' => [
                            'Content-Type'        => 'application/json',
                            'Accept'              => 'application/vnd.vtex.ds.v10+json',
                            'X-VTEX-API-AppKey'   => $this->_appKey,
                            'X-VTEX-API-AppToken' => $this->_appToken,
                        ] + $headers,
                    'query' => $queryParams,
                ];

                if (strtoupper($method) !== 'GET' && !empty($json)) {
                    $options['json'] = $json;
                }

                $response = $this->_httpClient->request($method, $this->_host . $endpoint, $options);

                if (in_array($response->getStatusCode(), [200, 206])) {
                    return $response;
                }
            } catch (\Exception $e) {
                if (method_exists($e, 'getResponse') &&
                    method_exists($e->getResponse(), 'getStatusCode') &&
                    method_exists($e->getResponse(), 'getBody')) {
                    $response = $e->getResponse();
                    $code = $response->getStatusCode();
                    $body = (string)$e->getResponse()->getBody();
                    $decoded = json_decode($body);
                    $apiMessage = $decoded->Message ?? $decoded->error->message ?? null;
                    $message = $code < 400
                        ? $e->getMessage()
                        : ($apiMessage ?? (trim($body) !== '' ? mb_strimwidth(trim($body), 0, 500, '...') : $code));

                    $this->_logger->error("Error [" . $code . "] " . $message . " " . $endpoint);
                    if ($response->getStatusCode() == 429) {
                        $this->_logger->info("Too many request");
                        $retryAfter = (int)($response->getHeader('Retry-After')[0] ?? 0);
                        sleep($retryAfter > 0 ? $retryAfter : self::TOO_MANY_REQUESTS_SLEEP_SEC);
                    } elseif ($response->getStatusCode() >= 400 && $response->getStatusCode() < 500) {
                        // VTEX returns 400 for transient SQL Server timeouts on catalog search
                        if (strpos($apiMessage ?? $body, "Can't create search criteria!") !== false) {
                            $this->_logger->error("VTEX transient timeout on 400, retrying. endpoint: " . $endpoint);
                        } else {
                            throw new VTEXRequestException($message, $code, $endpoint, $queryParams);
                        }
                    } elseif (in_array($response->getStatusCode(), [500, 502, 503, 504])) {
                        $text = is_string($decoded) ? $decoded : $body;
                        if (strpos($text, 'não encontrado') !== false) {
                            throw new VTEXRequestException($message, $code, $endpoint, $queryParams);
                        }
                        $isVTEXServerError = true;
                        $this->_logger->info("VTEX Server error, endpoint: " . $endpoint . " queryParams: " . json_encode($queryParams));
                    } else {
                        throw new VTEXRequestException($message, $code, $endpoint, $queryParams, true);
                    }
                } else {
                    $this->_logger->error("Error at request attempt " . $e->getMessage());
                }
            }
            $attempts++;
            sleep(min(pow(self::DEFAULT_SLEEP_SEC, $attempts), self::MAX_SLEEP_SEC));
        }
        $this->_logger->info("Max request attempts reached");

        if (isset($isVTEXServerError) && $isVTEXServerError) {
            throw new VTEXRequestException($message . " (max attempts reached)", $code, $endpoint, $queryParams);
        }
        throw new VTEXException($endpoint);
    }

    /**
     * Sends a GET request to VTEX API
     * @param  [type] $endpoint    [description]
     * @param  array  $queryParams [description]
     * @return [type]              [description]
     */
    private function _getCustomersWithRetry($endpoint, $params, $requestHeaders, $page, $maxRetries = 5)
    {
        for ($retry = 0; $retry < $maxRetries; $retry++) {
            $response = $this->_get($endpoint, $params, $requestHeaders);
            $status   = $response->getStatusCode();

            // 429 / 408: exponential backoff + jitter, respecting Retry-After
            if ($status === 429 || $status === 408) {
                $retryAfter  = (int) ($response->getHeader('Retry-After')[0] ?? 0);
                $backoffMs   = (int) (pow(2, $retry) * 1000 * (0.5 + (mt_rand() / mt_getrandmax()) * 0.5));
                $waitMs      = max($retryAfter * 1000, $backoffMs);
                $this->_logger->warning("VTEX scroll {$status} on page {$page}, waiting {$waitMs}ms before retry", [
                    'page'        => $page,
                    'retry'       => $retry + 1,
                    'retry_after' => $retryAfter,
                    'backoff_ms'  => $backoffMs,
                ]);
                usleep($waitMs * 1000);
                continue;
            }

            if ($status !== 200) {
                return $response;
            }

            $hasHeaders = !empty($response->getHeader('REST-Content-Total'));

            if ($hasHeaders) {
                return $response;
            }

            $this->_logger->warning("VTEX missing headers in customers response, retrying...", [
                'page'  => $page,
                'retry' => $retry + 1,
            ]);
            sleep(1);
        }

        throw new \Exception("VTEX Scroll API failed after {$maxRetries} retries on page {$page}");
    }

    protected function _get($endpoint, $queryParams = [], $headers = [])
    {
        return $this->_request('GET', $endpoint, $queryParams, $headers);
    }

    protected function _post($endpoint, $queryParams = [], $headers = [], $json = [])
    {
        return $this->_request('POST', $endpoint, $queryParams, $headers, $json);
    }

    /**
     * Colecciones (clusters) de la cuenta, como mapa `clusterId => nombre`.
     *
     * Los items de un pedido traen los ids de cluster en `additionalInfo.productClusterId` pero no
     * sus nombres, y `name` es obligatorio en el campo nativo `collection` de la API de WoowUp. Este
     * es el unico endpoint que da la correspondencia id -> nombre para toda la cuenta, y en una sola
     * pasada: son ~5 requests para un catalogo tipico, contra una consulta por producto si se
     * resolviera desde el catalogo de productos.
     *
     * Se piden una sola vez por corrida y se memoizan: no cambian mientras el proceso vive.
     *
     * El mapa sale ordenado por clusterId a proposito. El orden en que se emiten las colecciones
     * dentro de la venta se hereda de aca, y el payload completo se hashea para la cache de ventas:
     * si dependiera del orden en que responde VTEX, el hash oscilaria y se re-postearia cada venta en
     * cada corrida.
     *
     * Nunca lanza: ante cualquier fallo devuelve lo que haya juntado, y las ventas salen sin
     * colecciones en vez de romper la corrida.
     *
     * @return array `[clusterId => nombre]`
     */
    public function getCollections(): array
    {
        if ($this->_collections !== null) {
            return $this->_collections;
        }

        $this->_collections = [];
        $page  = 1;
        $pages = 1;

        do {
            try {
                $response = $this->_get('/api/catalog_system/pvt/collection/search', [
                    'page'     => $page,
                    'pageSize' => self::COLLECTIONS_PAGE_SIZE,
                ]);

                if ($response->getStatusCode() !== 200) {
                    $this->_logger->info("Could not fetch collections page $page: HTTP " . $response->getStatusCode());
                    break;
                }

                $body = json_decode($response->getBody(), true);
                if (!is_array($body) || !isset($body['items']) || !is_array($body['items'])) {
                    $this->_logger->info("Unexpected collections payload on page $page");
                    break;
                }

                foreach ($body['items'] as $collection) {
                    if (!is_array($collection) || !isset($collection['id'], $collection['name'])) {
                        continue;
                    }
                    $this->_collections[(string) $collection['id']] = (string) $collection['name'];
                }

                $pages = (int) ($body['paging']['pages'] ?? 1);
            } catch (\Throwable $e) {
                $this->_logger->error("Error fetching collections page $page: " . $e->getMessage());
                break;
            }
        } while (++$page <= $pages);

        ksort($this->_collections, SORT_NATURAL);
        $this->_logger->info("Fetched " . count($this->_collections) . " collections");

        return $this->_collections;
    }

    public function getAccountConfig()
    {
        return $this->accountConfig ?? null;
    }

}