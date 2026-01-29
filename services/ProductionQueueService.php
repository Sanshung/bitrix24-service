<?php
namespace Services;

use Lib\BitrixClient;
use Exception;

class ProductionQueueService
{
    private BitrixClient $bx;
    private LoggerService $log;
    private array $cfg;
    private array $cache = [];

    public function __construct(BitrixClient $bx, LoggerService $log, array $cfg)
    {
        $this->bx = $bx;
        $this->log = $log;
        $this->cfg = $cfg;
    }

    /**
     * Проверьте, находится ли уже производственная задача в очереди
     */
    public function isInQueue(int $componentId, int $dealId = 0, $stockId = 0): bool
    {
        $filter = [
            'PROPERTY_121' => $componentId
        ];
        
        if ($dealId > 0) {
            $filter['PROPERTY_137'] = $dealId;
        }
        if ($stockId > 0) {
            $filter['PROPERTY_141'] = $stockId;
        }
        
        try {
            $result = $this->bx->call('lists.element.get', [
                'IBLOCK_TYPE_ID' => 'bitrix_processes',
                'IBLOCK_ID' => $this->getQueueListId(),
                'FILTER' => $filter,
                'SELECT' => ['ID']
            ]);
            
            return !empty($result);
            
        } catch (Exception $e) {
            $this->log->error('Не удалось проверить очередь производства', [
                'componentId' => $componentId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Добавить новую производственную задачу в очередь
     */
    public function addToQueue(int $dealId, int $productId, int $componentId, int $qty, array $params = [], $stockName = [], $stockID = 0)
    {
        if ($this->isInQueue($componentId, $dealId, $stockID)) {
            $this->log->warning('Производственная задача уже в очереди', [
                'componentId' => $componentId,
                'dealId' => $dealId
            ]);
            return 0;
        }
        
        try {
            $stockService = new StockService($this->bx, $this->log, $this->cfg);
            $OrgStructure = $stockService->getOrgStructure();
            $otvetstveni = $OrgStructure[$stockName]??5;
            
            $elementId = $this->bx->call('lists.element.add', [
                'IBLOCK_TYPE_ID' => 'bitrix_processes',
                'IBLOCK_ID' => $this->getQueueListId(),
                'ELEMENT_CODE' => 'TASK_' . time() . '_' . $componentId,
                'FIELDS' => [
                    'NAME' => 'Задание на производство #' . $componentId . ' (заказ #' . $dealId . ')',
                    'ACTIVE' => 'Y',
                    'ACTIVE_FROM' => (new \DateTime())->format('d.m.Y H:i:s'),
                    'IBLOCK_SECTION_ID' => false,
                    'PROPERTY_137' => $dealId,
                    'PROPERTY_121' => $componentId,
                    //'COMPONENT_ID' => $componentId,
                    'PROPERTY_147' => $qty,
                    'PROPERTY_139' => 'NEW',
                    'PROPERTY_117' => $stockName,
                    'PROPERTY_141' => $stockID,
                    'PROPERTY_145' => $otvetstveni,
                ]
            ]);
            
            if ($elementId) {
                $this->log->info('Добавлено в очередь на производство', [
                    'elementId' => $elementId,
                    'dealId' => $dealId,
                    'componentId' => $componentId,
                    'qty' => $qty
                ]);
                return (int)$elementId;
            }
            
            throw new Exception('Не удалось добавить элемент в очередь производства.');
            
        } catch (Exception $e) {
            $this->log->error('Не удалось добавить в очередь производства', [
                'dealId' => $dealId,
                'componentId' => $componentId,
                'qty' => $qty,
                'error' => $e->getMessage()
            ]);
            return 0;
        }
    }
    
    /**
     * Получить идентификатор списка очередей из конфигурации или кэша
     */
    private function getQueueListId(): int
    {
        if (empty($this->cache['queueListId'])) {
            $this->cache['queueListId'] = $this->cfg['QUEUE_LIST_ID'] ?? 0;
            
            if (!$this->cache['queueListId']) {
                throw new Exception('Идентификатор списка производственных очередей не настроен');
            }
        }
        
        return (int)$this->cache['queueListId'];
    }
    
    /**
     * Обновление статуса производственной задачи
     */
    public function updateStatus(int $taskId, string $status, array $additionalFields = []): bool
    {
        try {
            $fields = ['UF_STATUS' => $status];
            
            if (!empty($additionalFields)) {
                $fields = array_merge($fields, $additionalFields);
            }
            
            $result = $this->bx->call('lists.element.update', [
                'IBLOCK_TYPE_ID' => 'bitrix_processes',
                'IBLOCK_ID' => $this->getQueueListId(),
                'ELEMENT_ID' => $taskId,
                'FIELDS' => [
                    'PROPERTY_VALUES' => $fields
                ]
            ]);
            
            if ($result) {
                $this->log->info('Обновленный статус производственной задачи', [
                    'taskId' => $taskId,
                    'status' => $status
                ]);
                return true;
            }
            
            throw new Exception('Не удалось обновить статус');
            
        } catch (Exception $e) {
            $this->log->error('Не удалось обновить статус производственной задачи.', [
                'taskId' => $taskId,
                'status' => $status,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
    
    /**
     * Получить активные производственные задачи для компонента
     */
    public function getActiveTasks(int $componentId): array
    {
        try {
            $result = $this->bx->call('lists.element.get', [
                'IBLOCK_TYPE_ID' => 'bitrix_processes',
                'IBLOCK_ID' => $this->getQueueListId(),
                'filter' => [
                    'PRODUCT' => $componentId,
                    'STATUS' => ['COMPLETED', 'STARTED']
                ],
                'select' => ['ID', 'NAME', 'QUANTITY', 'STATUS']
            ]);
            
            return is_array($result) ? $result : [];
            
        } catch (Exception $e) {
            $this->log->error('Не удалось получить активные производственные задачи', [
                'componentId' => $componentId,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }
}
