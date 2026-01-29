<?php
return [
    // Вебхук формат: https://{portal}.bitrix24.{zone}/rest/{user_id}/{webhook_code}/
    'B24_WEBHOOK' => '',
    'RUN_AT_HOUR' => 10, // запуск по расписанию (локальное время сервера)
    // Статусы сделок, которые считаем активными
    'ACTIVE_STAGES' => ['NEW', 'TO_PROCESS'],
    // Источники сделок, которые считаем целевыми
    'SOURCE_ID' => ['OZON', 'WILDBERRIES'],
    // ID списков и полей (примерные placeholders, замените на ваши)
    'LIST_COMPONENTS_ID' => 39, // список "Возможные составляющие"
    'LIST_BP_PRODUCTION_ID' => 23, // список/шаблон БП на производство
    'UF_PRODUCT_COMPONENTS_FIELD' => 'property111', // поле товара с множеством компонентов(составляющие)
    'LIST_PROP_PRODUCT_ID' => 'ufCrm5Product', // id заготовки
    'LIST_PROP_MIN' => 'ufCrm5Min', // мин количество
    'LIST_PROP_COMPLECT_COUNT' => 'ufCrm51761304248038', // Число деталей в этом комплекте
    'LIST_PROP_STOCK' => 'ufCrm5Workshop', // мин количество
    'QUEUE_LIST_ID' => '37', // id смарт процесса составляющие
    'WAREHOUSES' => [
        // пример соответствия: ID цеха => код
        1 => 'BASIC', //Основной склад хранения
        3 => 'PURCHASE_MATERIALS', //Закуп материалов
        5 => 'LASER', //Лазерная резка заготовок
        7 => 'BENDING_WORKPIECES', //Гибка заготовок
        9 => 'ROLLING', //Вальцовка
        11 => 'WELDING', //Сварка заготовок
        13 => 'CLEANING', //Зачистка заготовок
        15 => 'POWDER_COATING', //Порошковая покраска
        17 => 'PAINTING_ENAMEL', //Покраска термостойкой эмалью
        19 => 'DRILLING', //Сверловка
        21 => 'ASSEMBLY', //Сборка-Упаковка
        23 => 'SHIPMENT', //Отгрузка товара
    ],
    // Настройки уведомлений
    'NOTIFY' => [
        'ADMIN_USER_ID' => 1, // пользователь Bitrix24 для уведомлений в портал
        'EMAILS' => ['shakleinserg@gmail.com'],
    ],
    // Логи
    'LOG_FILE' => __DIR__ . '/../logs/production.log',
];
