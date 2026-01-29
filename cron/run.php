<?php
// Enable error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
require __DIR__ . '/../autoload.php';

use Lib\BitrixClient;
use Services\{LoggerService,
    NotificationService,
    OrderService,
    ProductService,
    StockService,
    ProductionQueueService,
    WorkflowService
};

$cfg = require __DIR__ . '/../config/settings.php';
$log = new LoggerService($cfg['LOG_FILE']);
$bx = new BitrixClient($cfg['B24_WEBHOOK']);
$notify = new NotificationService($bx, $log, $cfg);

$hour = (int)date('G');
if ($hour !== (int)$cfg['RUN_AT_HOUR']) {
    //$log->info('Пропустить по расписанию', ['now' => $hour, 'target' => $cfg['RUN_AT_HOUR']]);
    // exit; // снимите комментарий для жёсткого расписания
}

$order = new OrderService($bx, $log, $cfg);
$product = new ProductService($bx, $log, $cfg);
$stock = new StockService($bx, $log, $cfg);
$queue = new ProductionQueueService($bx, $log, $cfg);
$workflow = new WorkflowService($bx, $log, $cfg);


try {
    $deals = $order->getActiveDeals();
    
    foreach ($deals as $deal) {
        $dealId = (int)$deal['ID'];
        $rows = $product->getDealProducts($dealId);
        if (empty($rows)) {
            $log->info('Нет товаров в сделке', ['deal' => $dealId]);
            $notify->dealTimeline("Ошибка: нет товаров", $dealId);
            continue;
        }
        
        foreach ($rows as $row) {
            $productId = (int)$row['PRODUCT_ID'];
            if ($productId == 0) {
                $notify->dealTimeline("Ошибка: нет товаров", $dealId);
                continue;
            }
            $qty = (int)$row['QUANTITY'];
            $components = $product->getProductComponents($productId); //составляющие
            
            if ( ! $components) {
                $log->error('Нет компонентов для продукта', ['deal' => $dealId, 'product' => $productId]);
                $notify->portalMessage("В товаре #$productId не заполнены составляющие. Сделка #$dealId");
                continue;
            }
            
            foreach ($components as $componentId) {
                if ($queue->isInQueue($componentId, $dealId)) {
                    $log->info('Уже в очереди, пропустите', compact('dealId', 'productId', 'componentId'));
                    continue;
                }
                
                $s = $stock->getComponentStock($componentId);
                $stockName = $stock->getComponentStockName($componentId); //Получаем список складов для производства
                
                if ($s['available'] >= $s['min_required']) {
                    $log->info('Достаточно запасов, пропустите производство', ['component' => $componentId]);
                    continue;
                }
                
                $needQty = max(0, $s['min_required'] - $s['available']);
                if ($needQty <= 0) {
                    $log->info('Достаточно запасов, пропустите производство', ['component' => $componentId]);
                    continue;
                }
                
                $stockID = array_key_first($stockName);
                
                //Добавить новую производственную задачу в очередь
                $wfId = $queue->addToQueue($dealId, $productId, $componentId, $needQty, [], $stockName[$stockID], $stockID);
                if ($wfId) {
                    $log->info("Запущен БП #$wfId для компонента #$componentId (сделка #$dealId, нужно $needQty шт.)",
                        ['component' => $componentId]);
                    $notify->portalMessage("Запущен БП #$wfId для компонента #$componentId (сделка #$dealId, нужно $needQty шт.)");
                }
            }
        }
    }
    
    $log->info('Cron finished');
} catch (Throwable $e) {
    $log->error('Cron fatal', ['e' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
    $notify->portalMessage('Ошибка Cron: ' . $e->getMessage());
}
