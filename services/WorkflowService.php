<?php
namespace Services;

use Lib\BitrixClient;
use Exception;

class WorkflowService
{
    private BitrixClient $bx;
    private LoggerService $log;
    private array $cfg;
    private array $workflowTemplates = [];

    public function __construct(BitrixClient $bx, LoggerService $log, array $cfg)
    {
        $this->bx = $bx;
        $this->log = $log;
        $this->cfg = $cfg;
    }

    /**
     * Запустить производственный процесс для компонента
     */
    public function startProductionWorkflow(int $dealId, int $productId, int $componentId, int $quantity, array $params = []): ?array
    {
        try {
            // Get workflow template ID for this component type
            $templateId = $this->getWorkflowTemplateId($componentId);
            
            if (!$templateId) {
                throw new Exception('Шаблон рабочего процесса для компонента не найден');
            }

            // Подготовка типа документа (с использованием списков для производственных задач)
            $documentType = [
                'lists',
                'Bitrix\Lists\BizprocDocumentLists',
                'lists_' . $this->cfg['PRODUCTION_LIST_ID']
            ];

            // Prepare workflow parameters
            $workflowParameters = array_merge([
                'DealId' => $dealId,
                'ProductId' => $productId,
                'ComponentId' => $componentId,
                'Quantity' => $quantity,
                'TargetWorkshop' => $this->getTargetWorkshop($componentId),
                'CreatedBy' => $this->cfg['SYSTEM_USER_ID'] ?? 1,
                'CreatedDate' => (new \DateTime())->format('Y-m-d H:i:s'),
            ], $params);

            // Запустить рабочий процесс
            $result = $this->bx->call('bizproc.workflow.start', [
                'TEMPLATE_ID' => $templateId,
                'DOCUMENT_ID' => $documentType,
                'PARAMETERS' => $workflowParameters,
                'WORKFLOW_STARTED_BY' => $this->cfg['SYSTEM_USER_ID'] ?? 1,
            ]);

            if (empty($result['ID'])) {
                throw new Exception('Не удалось запустить рабочий процесс');
            }

            $workflowId = $result['ID'];
            
            $this->log->info('Запущен производственный процесс', [
                'workflowId' => $workflowId,
                'templateId' => $templateId,
                'componentId' => $componentId,
                'quantity' => $quantity,
                'dealId' => $dealId
            ]);

            return [
                'workflowId' => $workflowId,
                'templateId' => $templateId,
                'status' => 'STARTED'
            ];

        } catch (Exception $e) {
            $this->log->error('Не удалось запустить производственный процесс', [
                'componentId' => $componentId,
                'dealId' => $dealId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return null;
        }
    }

    /**
     * Получить идентификатор шаблона рабочего процесса для компонента
     */
    private function getWorkflowTemplateId(int $componentId): ?string
    {
        // Cache templates to avoid repeated API calls
        if (empty($this->workflowTemplates)) {
            try {
                $templates = $this->bx->call('bizproc.workflow.template.list', [
                    'filter' => [
                        'ACTIVE' => 'Y',
                        'DOCUMENT_TYPE' => ['lists', 'Bitrix\Lists\BizprocDocumentLists', 'lists_' . $this->cfg['PRODUCTION_LIST_ID']]
                    ],
                    'select' => ['ID', 'NAME', 'PARAMETERS']
                ]);

                foreach ($templates as $template) {
                    $this->workflowTemplates[$template['ID']] = $template;
                }
            } catch (Exception $e) {
                $this->log->error('Не удалось загрузить шаблоны рабочих процессов.', [
                    'error' => $e->getMessage()
                ]);
                return null;
            }
        }
        
        // В реальной реализации вам может потребоваться сопоставить типы компонентов с шаблонами.
        // На данный момент возвращаем первый доступный шаблон.
        return !empty($this->workflowTemplates) ? array_key_first($this->workflowTemplates) : null;
    }

    /**
     * Получить целевую мастерскую для компонента
     */
    private function getTargetWorkshop(int $componentId): string
    {
        // В реальной реализации это будет проверять свойства компонента
        // для определения подходящего цеха
        return $this->cfg['DEFAULT_WORKSHOP'] ?? 'DEFAULT_WORKSHOP';
    }

    /**
     * Получить статус рабочего процесса
     */
    public function getWorkflowStatus(string $workflowId): ?array
    {
        try {
            $result = $this->bx->call('bizproc.workflow.instance.get', [
                'ID' => $workflowId,
                'SELECT' => ['ID', 'STARTED', 'STARTED_BY', 'WORKFLOW', 'STATE', 'STATE_TITLE']
            ]);

            if (empty($result)) {
                throw new Exception('Рабочий процесс не найден');
            }

            return [
                'id' => $result['ID'],
                'started' => $result['STARTED'],
                'startedBy' => $result['STARTED_BY'],
                'state' => $result['STATE'],
                'stateTitle' => $result['STATE_TITLE'],
                'isRunning' => $result['STATE'] !== 'Completed' && $result['STATE'] !== 'Terminated',
                'isCompleted' => $result['STATE'] === 'Completed',
                'isTerminated' => $result['STATE'] === 'Terminated'
            ];

        } catch (Exception $e) {
            $this->log->error('Не удалось получить статус рабочего процесса', [
                'workflowId' => $workflowId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Выполнить задачу рабочего процесса
     */
    public function completeTask(int $taskId, array $fields, int $userId): bool
    {
        try {
            $result = $this->bx->call('bizproc.task.complete', [
                'TASK_ID' => $taskId,
                'USER_ID' => $userId,
                'FIELDS' => $fields
            ]);

            if ($result === true) {
                $this->log->info('Завершенная задача рабочего процесса', [
                    'taskId' => $taskId,
                    'userId' => $userId
                ]);
                return true;
            }

            throw new Exception('Не удалось выполнить задачу');

        } catch (Exception $e) {
            $this->log->error('Не удалось завершить задачу рабочего процесса', [
                'taskId' => $taskId,
                'userId' => $userId,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Получить активные задачи для пользователя
     */
    public function getUserTasks(int $userId, array $filter = []): array
    {
        try {
            $defaultFilter = [
                'USER_ID' => $userId,
                'STATUS' => '1', // Active tasks
                'IS_INBOX' => 'Y'
            ];

            $result = $this->bx->call('bizproc.task.list', [
                'filter' => array_merge($defaultFilter, $filter),
                'select' => ['ID', 'WORKFLOW_ID', 'ACTIVITY', 'ACTIVITY_NAME', 'MODIFIED', 'STATUS']
            ]);

            return is_array($result) ? $result : [];

        } catch (Exception $e) {
            $this->log->error('Не удалось получить пользовательские задачи', [
                'userId' => $userId,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }
}
