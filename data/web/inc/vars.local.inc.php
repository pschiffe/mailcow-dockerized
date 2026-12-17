<?php

if (getenv('ENABLE_ROUNDCUBE') === 'y') {
    $MAILCOW_APPS[] = [
        'name' => 'Roundcube',
        'link' => '/rc/',
        'user_link' => '/rc/',
        'hide' => false,
    ];
}
