<?php

// Сообщения проверок ввода. Перечислены только правила, которые использует приложение.
return [
    'required' => 'Заполните поле «:attribute».',
    'string' => 'Поле «:attribute» должно быть текстом.',
    'email' => 'Введите настоящий адрес почты.',
    'integer' => 'Поле «:attribute» должно быть целым числом.',
    'array' => 'Поле «:attribute» заполнено неверно.',
    'distinct' => 'В поле «:attribute» есть повторы.',
    'in' => 'В поле «:attribute» недопустимое значение.',
    'timezone' => 'Выберите часовой пояс из списка.',
    'current_password' => 'Текущий пароль указан неверно.',
    'min' => [
        'string' => 'Поле «:attribute» должно быть не короче :min знаков.',
        'array' => 'Выберите хотя бы одно значение в поле «:attribute».',
        'numeric' => 'Поле «:attribute» должно быть не меньше :min.',
    ],
    'max' => [
        'string' => 'Поле «:attribute» должно быть не длиннее :max знаков.',
        'array' => 'В поле «:attribute» слишком много значений.',
        'numeric' => 'Поле «:attribute» должно быть не больше :max.',
    ],
    'attributes' => [
        'email' => 'Email',
        'password' => 'Пароль',
        'current_password' => 'Текущий пароль',
        'token' => 'Ссылка',
        'timezone' => 'Часовой пояс',
        'atmDenominations' => 'Купюры банкомата',
        'stateVersion' => 'Версия',
    ],
];
