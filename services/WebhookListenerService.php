<?php
namespace Services;

use Exception;
use Lib\BitrixClient;

class WebhookListenerService
{
    private BitrixClient $bx;
    private LoggerService $log;
    private WarehouseService $warehouseService;
    private ProductionQueueService $queueService;
    private WorkflowService $workflowService;
    private OrderService $orderService;
    private array $cfg;

    public function __construct(
        BitrixClient $bx, 
        LoggerService $log, 
        WarehouseService $warehouseService,
        ProductionQueueService $queueService,
        WorkflowService $workflowService,
        OrderService $orderService,
        array $cfg
    ) {
        $this->bx = $bx;
        $this->log = $log;
        $this->warehouseService = $warehouseService;
        $this->queueService = $queueService;
        $this->workflowService = $workflowService;
        $this->orderService = $orderService;
        $this->cfg = $cfg;
    }

    /**
     * Обработка входящих веб-хуков из семинаров
     */
    public function handle(array $data): array
    {
        try {
            // Validate required fields
            $required = ['product_id', 'amount', 'workshop_id', 'dealId']; //, 'task_id', 'status'
            foreach ($required as $field) {
                if (!isset($data[$field])) {
                    throw new Exception("Отсутствует обязательное поле: {$field}");
                }
            }

            $productId = (int)$data['product_id'];
            $componentId = (int)$data['component_id'];
            $quantity = (int)$data['amount'];
            $workshopId = (int)$data['workshop_id'];
            $dealId = (int)$data['dealId'];
            $prevWarehouseId = (int)$data['prev_workshop_id']; //предыдущий слад
            $nextWarehouseId = (int)$data['next_workshop_id']; //следующий слад
            $nextWarehouseName = $data['next_workshop_name']; //следующий слад

            $this->log->info('Webhook received', $data);
            
            // Запись продукции на складе
            $this->warehouseService->income($workshopId, $prevWarehouseId, $productId, $quantity);
            
            if($nextWarehouseId > 0){
                $this->log->info("запустить БП для компонента #$componentId (сделка #$dealId, нужно $quantity шт.)",
                ['component' => $componentId]);
                //Добавить новую производственную задачу в очередь
                $wfId = $this->queueService->addToQueue($dealId, $productId, $componentId, $quantity, [], $nextWarehouseName, $nextWarehouseId);
                if ($wfId) {
                    $this->log->info("Запущен БП #$wfId для компонента #$componentId (сделка #$dealId, нужно $quantity шт.)",
                        ['component' => $componentId]);
                    $this->log->portalMessage("Запущен БП #$wfId для компонента #$componentId (сделка #$dealId, нужно $quantity шт.)");
                }
            }
            else{
                $this->log->info("пеняем статус сделки на Ожидают отгрузки (сделка #$dealId, нужно $quantity шт.)",
                ['component' => $componentId]);
                //пеняем статус сделки на Ожидают отгрузки
                $this->orderService->setDealStage($dealId);
            }

            return [
                'success' => true,
                //'data' => $result
            ];

        } catch (Exception $e) {
            $this->log->error('Обработка веб-перехвата не удалась', [
                'error' => $e->getMessage(),
                'data' => $data,
                'trace' => $e->getTraceAsString()
            ]);
            
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Выполнение производственной задачи
     */
    private function handleCompletedTask(int $componentId, int $quantity, int $workshopId, int $taskId, array $data): array
    {
        // Получить подробную информацию о задаче
        $task = $this->queueService->getTaskDetails($taskId);
        if (!$task) {
            throw new Exception("Задача {$taskId} не найдена");
        }

        // Обновить статус задачи в очереди
        $this->queueService->updateStatus($taskId, 'COMPLETED', [
            'UF_COMPLETED_AT' => (new \DateTime())->format('Y-m-d H:i:s'),
            'UF_ACTUAL_QUANTITY' => $quantity,
            'UF_WORKSHOP_NOTES' => $data['notes'] ?? ''
        ]);
        
        // Получить целевой склад для этого цеха
        //$targetWarehouseId = $this->getTargetWarehouseId($workshopId);
        
        // Запись продукции на складе
        $this->warehouseService->income($workshopId, $componentId, $quantity, [
            'DOCUMENT_PRODUCTS' => [
                [
                    'PRODUCT_ID' => $componentId,
                    'AMOUNT' => $quantity,
                    'PURCHASING_PRICE' => $data['unit_cost'] ?? 0,
                    'CUSTOM_FIELDS' => [
                        'UF_TASK_ID' => $taskId,
                        'UF_WORKSHOP_ID' => $workshopId
                    ]
                ]
            ]
        ]);
        
        // Завершить задачу рабочего процесса, если у нас есть идентификатор задачи рабочего процесса
        if (!empty($data['workflow_task_id'])) {
            $this->workflowService->completeTask(
                (int)$data['workflow_task_id'],
                ['RESULT' => 'Completed', 'COMMENT' => 'Производство завершено цехом'],
                $this->cfg['SYSTEM_USER_ID'] ?? 1
            );
        }

        // Зарегистрировать завершение
        $this->log->info('Производственное задание выполнено', [
            'taskId' => $taskId,
            'componentId' => $componentId,
            'quantity' => $quantity,
            'workshopId' => $workshopId,
            'warehouseId' => $targetWarehouseId
        ]);

        return [
            'taskId' => $taskId,
            'componentId' => $componentId,
            'quantity' => $quantity,
            'warehouseId' => $targetWarehouseId,
            'status' => 'COMPLETED'
        ];
    }

    /**
     * Обработка текущего обновления статуса
     */
    private function handleInProgressTask(int $taskId, array $data): array
    {
        $updateData = [
            'UF_STATUS' => 'IN_PROGRESS',
            'UF_STARTED_AT' => (new \DateTime())->format('Y-m-d H:i:s')
        ];

        if (!empty($data['assigned_to'])) {
            $updateData['UF_ASSIGNED_TO'] = (int)$data['assigned_to'];
        }

        $this->queueService->updateStatus($taskId, 'IN_PROGRESS', $updateData);

        return [
            'taskId' => $taskId,
            'status' => 'IN_PROGRESS'
        ];
    }

    /**
     * Обработка отмены или отклонения задачи
     */
    private function handleCancelledTask(int $taskId, string $status, array $data): array
    {
        $updateData = [
            'UF_STATUS' => $status,
            'UF_CANCELLED_AT' => (new \DateTime())->format('Y-m-d H:i:s'),
            'UF_CANCELLATION_REASON' => $data['reason'] ?? 'Причина не указана'
        ];

        $this->queueService->updateStatus($taskId, $status, $updateData);

        // Если есть задача рабочего процесса, завершите ее со статусом «Провал».
        if (!empty($data['workflow_task_id'])) {
            $this->workflowService->completeTask(
                (int)$data['workflow_task_id'],
                [
                    'RESULT' => 'Rejected',
                    'COMMENT' => $data['reason'] ?? 'Задача была отменена мастерской'
                ],
                $this->cfg['SYSTEM_USER_ID'] ?? 1
            );
        }

        return [
            'taskId' => $taskId,
            'status' => $status,
            'reason' => $data['reason'] ?? null
        ];
    }

    /**
     * Получить целевой идентификатор склада для мастерской
     */
    private function getTargetWarehouseId(int $workshopId): int
    {
        // В реальной реализации это сопоставило бы идентификаторы мастерских с соответствующими идентификаторами складов.
        // На данный момент возвращаем идентификатор склада по умолчанию из конфигурации.
        return $this->cfg['WORKSHOP_WAREHOUSE_MAP'][$workshopId] ?? $this->cfg['DEFAULT_WAREHOUSE_ID'] ?? 0;
    }

    /**
     * Проверьте подпись вебхука для безопасности
     */
    public function verifySignature(string $payload, string $signature): bool
    {
        $secret = $this->cfg['WEBHOOK_SECRET'] ?? '';
        $expected = hash_hmac('sha256', $payload, $secret);
        return hash_equals($expected, $signature);
    }
}
