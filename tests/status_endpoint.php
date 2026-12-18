<?php
// Execute the actual OCMOD-generated controller and model against a minimal fake registry.
if (PHP_SAPI !== 'cli' || $argc !== 2) {
    exit(1);
}
define('DB_PREFIX', 'oc_');
define('DIR_APPLICATION', sys_get_temp_dir() . '/probg-status-test-' . bin2hex(random_bytes(6)) . '/');
class Model { public $db; public $cache; public $config; }
class Controller {
    public $load; public $request; public $session; public $user; public $language;
    public $response; public $model_catalog_product; public $model_extension_module_probg_product_status; public $model_localisation_stock_status;
}
require $argv[1] . '/admin/model/catalog/product.php';
require $argv[1] . '/admin/controller/catalog/product.php';
require $argv[1] . '/admin/model/localisation/stock_status.php';
function verify($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
class FakeDb {
    public $product = array('product_id' => 17, 'status' => '0', 'quantity' => 9, 'sort_order' => 4, 'price' => '12.00', 'stock_status_id' => '5');
    public $extended = false;
    public $writes = 0;
    public $stockWrites = 0;
    public $stockStatuses = array(5 => 'In Stock', 123 => '<Custom & translated>');
    public $dropOnWrite = false;
    public function query($sql) {
        if (strpos($sql, 'SHOW COLUMNS') === 0) {
            return (object)array('num_rows' => (int)$this->extended);
        }
        if (strpos($sql, 'SELECT DISTINCT * FROM') === 0) {
            return (object)array('row' => $this->product);
        }
        if (preg_match("/\\ASELECT \\* FROM oc_stock_status WHERE stock_status_id = '([0-9]+)' AND language_id = '1'\\z/", $sql, $m)) {
            return (object)array('row' => isset($this->stockStatuses[(int)$m[1]]) ? array('stock_status_id' => $m[1], 'name' => $this->stockStatuses[(int)$m[1]]) : array());
        }
        if (preg_match("/\\AUPDATE oc_product p INNER JOIN oc_stock_status ss ON ss.stock_status_id = '([0-9]+)' AND ss.language_id = '1' SET p.stock_status_id = ss.stock_status_id, p.date_modified = NOW\\(\\) WHERE p.product_id = '17'\\z/", $sql, $m)) {
            if ($this->dropOnWrite) { unset($this->stockStatuses[(int)$m[1]]); }
            if ($this->product && isset($this->stockStatuses[(int)$m[1]])) {
                $this->product['stock_status_id'] = $m[1];
                $this->stockWrites++;
            }
            return;
        }
        if (preg_match("/\\AUPDATE oc_product SET status = '([01])', date_modified = NOW\\(\\) WHERE product_id = '17' AND status IN \\(0, 1\\)\\z/", $sql, $m)) {
            if (in_array($this->product['status'], array('0', '1'), true)) {
                $this->product['status'] = $m[1];
                $this->writes++;
            }
            return;
        }
        throw new RuntimeException('Unexpected SQL: ' . $sql);
    }
}
class FakeCompanion {
    public $ready = false;
    public $calls = 0;
    public $db;
    public function isWriteReady() { return $this->ready; }
    public function bulkSetStatus($ids, $selection) {
        verify($this->ready && $ids === array(17), 'delegation scope');
        $this->calls++;
        $this->db->product['status'] = $selection === 0 ? '0' : '1';
        $this->db->product['probg_unavailable'] = $selection === 3 ? '1' : '0';
    }
}
class CombinedController extends ControllerCatalogProduct { public function probgBulkStatus() {} }
function fixture($combined = false) {
    $c = $combined ? new CombinedController() : new ControllerCatalogProduct();
    $c->model_catalog_product = new ModelCatalogProduct();
    $model = $c->model_catalog_product;
    $model->db = new FakeDb();
    $model->cache = new class {
        public $clears = 0;
        public function delete($key) { verify($key === 'product', 'cache key'); $this->clears++; }
    };
    $model->config = new class { public function get($key) { return 1; } };
    $c->load = new class { public function language($route) {} public function model($route) {} };
    $c->language = new class { public function get($key) { return $key; } };
    $c->request = (object)array('get' => array('user_token' => 'fixture'), 'post' => array('product_id'=>'17','status'=>'1'), 'server'=>array('REQUEST_METHOD'=>'POST'));
    $c->session = (object)array('data'=>array('user_token'=>'fixture'));
    $c->user = new class {
        public $access = true;
        public $modify = true;
        public function hasPermission($kind, $route) { return $route === 'catalog/product' && $this->$kind; }
    };
    $c->response = new class {
        public $json;
        public function addHeader($header) {}
        public function setOutput($output) { $this->json = json_decode($output, true); }
    };
    $c->model_extension_module_probg_product_status = new FakeCompanion();
    $c->model_extension_module_probg_product_status->db = $model->db;
    $c->model_localisation_stock_status = new ModelLocalisationStockStatus();
    $c->model_localisation_stock_status->db = $model->db;
    $c->model_localisation_stock_status->config = $model->config;
    return $c;
}
function action($c, $status, $ok) {
    $c->request->post['status'] = $status;
    $c->probgUpdateProductStatus();
    $json = $c->response->json;
    verify($ok ? (!empty($json['success']) && $json['status'] === (int)$status) :
        (!empty($json['error']) && empty($json['success'])), 'Unexpected response: ' . json_encode($json));
}
$c = fixture();
$db = $c->model_catalog_product->db;
action($c, '1', true);
action($c, '0', true);
verify($db->writes === 2 && $c->model_catalog_product->cache->clears === 2, 'native writes and cache');
verify($db->product['quantity'] === 9 && $db->product['sort_order'] === 4 && $db->product['price'] === '12.00', 'other fields unchanged');
foreach (array('2','3','01', true, null, array(1), '-1', '1 OR 1=1') as $bad) { action($c, $bad, false); }
foreach (array('17x', '0', '2147483648', array(17), true) as $bad) {
    $c->request->post['product_id'] = $bad;
    action($c, '1', false);
}
$c->request->post['product_id'] = '17';
$c->request->get['user_token'] = 'wrong';
action($c, '1', false);
$c->request->get['user_token'] = 'fixture';
$c->request->server['REQUEST_METHOD'] = 'GET';
action($c, '1', false);
$c->request->server['REQUEST_METHOD'] = 'POST';
$c->user->modify = false;
action($c, '1', false);
$c->user->modify = true;
$c->user->access = false;
action($c, '1', false);
$c->user->access = true;
$db->product['status'] = '2';
action($c, '1', false);
verify($db->product['status'] === '2', 'importer status preserved');
$db->product = array();
action($c, '1', false);
verify($db->writes === 2, 'rejections did not mutate');

$c = fixture();
$db = $c->model_catalog_product->db;
$db->extended = true;
$db->product['probg_unavailable'] = '1';
action($c, '1', false);
verify($db->writes === 0, 'orphan extended schema is protected');

$dir = DIR_APPLICATION . 'model/extension/module';
mkdir($dir, 0700, true);
file_put_contents($dir . '/probg_product_status.php', '<?php // test presence marker');
try {
    $c = fixture(true);
    $db = $c->model_catalog_product->db;
    action($c, '1', false); // presence without schema
    $db->extended = true;
    $db->product['probg_unavailable'] = '0';
    action($c, '3', false); // staging gate locked
    $c->model_extension_module_probg_product_status->ready = true;
    action($c, '3', true);
    verify($db->product['status'] === '1' && $db->product['probg_unavailable'] === '1', 'extended selection');
    action($c, '1', true);
    action($c, '0', true);
    verify($db->writes === 0 && $c->model_extension_module_probg_product_status->calls === 3, 'all extended writes delegate');
} finally {
    unlink($dir . '/probg_product_status.php');
    rmdir($dir);
    rmdir(dirname($dir));
    rmdir(dirname(dirname($dir)));
    rmdir(DIR_APPLICATION);
}
echo "Status endpoint regressions passed\n";

function stockAction($c, $stock_status_id, $ok) {
    $c->request->post['stock_status_id'] = $stock_status_id;
    $c->probgUpdateProductStockStatus();
    $json = $c->response->json;
    verify($ok ? (!empty($json['success']) && $json['stock_status_id'] === (int)$stock_status_id) :
        (!empty($json['error']) && empty($json['success'])), 'Unexpected stock status response: ' . json_encode($json));
}
$c = fixture();
$db = $c->model_catalog_product->db;
$db->extended = true;
$db->product['status'] = '2'; // Stock Status is independent of the importer's native status.
$db->product['probg_unavailable'] = '1';
$before = $db->product;
stockAction($c, '123', true);
verify($db->product['stock_status_id'] === '123', 'custom stock status saved');
$before['stock_status_id'] = '123';
verify($db->product === $before && $db->writes === 0, 'all other product fields unchanged');
verify($db->stockWrites === 1 && $c->model_catalog_product->cache->clears === 1, 'stock status write and product cache');
foreach (array('999', '0', '-1', '0123', '2147483648', true, null, array(123), '123 OR 1=1') as $bad) {
    stockAction($c, $bad, false);
}
foreach (array('17x', '0', '2147483648', array(17), true) as $bad) {
    $c->request->post['product_id'] = $bad;
    stockAction($c, '5', false);
}
$c->request->post['product_id'] = '17';
$c->request->get['user_token'] = 'wrong';
stockAction($c, '5', false);
$c->request->get['user_token'] = 'fixture';
$c->request->server['REQUEST_METHOD'] = 'GET';
stockAction($c, '5', false);
$c->request->server['REQUEST_METHOD'] = 'POST';
$c->user->modify = false;
stockAction($c, '5', false);
$c->user->modify = true;
$c->user->access = false;
stockAction($c, '5', false);
$c->user->access = true;
verify($db->stockWrites === 1, 'invalid requests never mutate the stock status');
$db->product['stock_status_id'] = '999'; // Stale or untranslated current option may be corrected.
stockAction($c, '5', true);
$db->dropOnWrite = true; // Simulate localisation row removal between validation and UPDATE.
stockAction($c, '123', false);
verify($db->product['stock_status_id'] === '5' && $db->stockWrites === 2, 'write boundary validates option existence');
$db->product = array();
stockAction($c, '5', false);
verify($db->stockWrites === 2, 'missing product causes no write');
echo "Stock status endpoint regressions passed\n";
