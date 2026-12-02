<?php

// Russian strings missing from Filament's own ru files. Merged over them by Laravel.

return [
    'checkbox_list' => [
        'required_description' => 'Выберите хотя бы один вариант.',
    ],
    'date_time_picker' => [
        'month_select' => ['label' => 'Месяц'],
        'year_input' => ['label' => 'Год'],
        'hour_input' => ['label' => 'Час'],
        'minute_input' => ['label' => 'Минута'],
        'second_input' => ['label' => 'Секунда'],
    ],
    'repeater' => [
        'reordering' => [
            'item' => 'Элемент',
            'position' => ':label, позиция :position из :count',
            'moved' => ':label перемещён на позицию :position из :count',
        ],
    ],
    'select' => [
        'actions' => [
            'clear' => ['label' => 'Очистить выбор'],
            'remove_option' => ['label' => 'Удалить :label'],
        ],
        'error_message' => 'Не удалось загрузить варианты. Попробуйте снова.',
        'required_description' => 'Выберите вариант.',
        'search_label' => 'Поиск',
    ],
];
