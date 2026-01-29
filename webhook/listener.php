<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
require __DIR__ . '/../autoload.php';

use Services\{LoggerService,
    OrderService,
    WebhookListenerService,
    WarehouseService,
    StockService,
    ProductService,
    WorkflowService,
    ProductionQueueService};
use Lib\BitrixClient;

$cfg = require __DIR__ . '/../config/settings.php';
$log = new LoggerService($cfg['LOG_FILE']);
$bx  = new BitrixClient($cfg['B24_WEBHOOK']);
$warehouse = new WarehouseService($bx, $log, $cfg);
$productService = new ProductService($bx, $log, $cfg);
$workflowService = new WorkflowService($bx, $log, $cfg);
$productionQueueService = new ProductionQueueService($bx, $log, $cfg);
$orderService = new OrderService($bx, $log, $cfg);
$stock = new StockService($bx, $log, $cfg);

$payload = file_get_contents('php://input');
$data = json_decode($payload, true);
if (!$data) {
    $data = $_POST ?: $_GET;
}
$data = $_GET;
//$log->info('data', ['data' => $data]);
//$log->info('GET', ['data' => $_GET]);

//$_GET = ["product_id"=>"1","amount"=>"2","warehouse_id"=>"49", "deal_id" => "11"];

$productId = (int)($_GET['product_id'] ?? 0);
$amount = (int)($_GET['amount'] ?? 0);
$warehouseId = (int)($_GET['warehouse_id'] ?? 0); //id склада в списке смарт процесса
$log->info('GET', ['data' => $_GET]);
$data['component_id'] = $productId;
$data['product_id'] = $productService->getSmartProductId($productId);

$listener = new WebhookListenerService($bx, $log, $warehouse, $productionQueueService, $workflowService, $orderService, $cfg);
$stockName = $stock->getComponentStockName($productId); //Получаем список складов для производства
$arWarehouse = $warehouse->getList();

$thisWarehouseId = $stockName[$warehouseId]; //узнаем название склада
$thisWarehouse = $arWarehouse[$thisWarehouseId]; //узнаем id склада
$data['workshop_id'] = $thisWarehouse;

$arPrevAndNext = $stock->getPrevAndNext($stockName, $warehouseId);

$log->info('arPrevAndNext', ['data' => $arPrevAndNext]);

$prevWarehouseName = $arPrevAndNext['prev']; //узнаем название склада. Предыдущий
if(!empty($prevWarehouseName)) {
    $prevWarehouse = $arWarehouse[$prevWarehouseName]; //узнаем id склада Предыдущий
    $data['prev_workshop_id'] = $prevWarehouse;
}

$nextWarehouseName = $arPrevAndNext['next']; //узнаем название склада. Следующий
if(!empty($nextWarehouseName)) {
    $nextWarehouse = $arWarehouse[$nextWarehouseName]; //узнаем id склада. Следующий
    $data['next_workshop_id'] = $arPrevAndNext['next_id'];
    $data['next_workshop_name'] = $nextWarehouseName;
}

$res = $listener->handle($data);
if ($res['ok']) {
    if ($productId && $amount) {
        if(empty($stockName[$warehouseId]) or $thisWarehouse == false) {
            $log->info('Вебхук обработан слад не найден ', ['product' => $productId, 'amount' => $amount]);
        }elseif(empty($data['workshop_id'])) {
            // если склад не передан, просто логируем
            $log->info('Вебхук обработан без склада', ['product' => $productId, 'amount' => $amount]);
        }
    }
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($res, JSON_UNESCAPED_UNICODE);
