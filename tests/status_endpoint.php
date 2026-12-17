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
    public $response; public $model_catalog_product; public $model_extension_module_probg_product_status;
}
require $argv[1] . '/admin/model/catalog/product.php';
require $argv[1] . '/admin/controller/catalog/product.php';
function verify($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
class FakeDb {
    public $product = array('product_id' => 17, 'status' => '0', 'quantity' => 9, 'sort_order' => 4, 'price' => '12.00');
    public $extended = false;
    public $writes = 0;
    public function query($sql) {
        if (strpos($sql, 'SHOW COLUMNS') === 0) {
            return (object)array('num_rows' => (int)$this->extended);
        }
        if (strpos($sql, 'SELECT DISTINCT * FROM') === 0) {
            return (object)array('row' => $this->product);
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
