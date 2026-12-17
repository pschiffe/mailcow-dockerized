<?php

foreach ($MAILCOW_APPS as $index => $app) {
    if ($app['link'] === '/SOGo/so') {
        $MAILCOW_APPS[$index]['name'] = 'SOGo';
        $MAILCOW_APPS[$index]['hide'] = in_array(strtolower((string) getenv('SKIP_SOGO')), ['y', 'yes'], true);
        break;
    }
}

if (getenv('ENABLE_ROUNDCUBE') === 'y') {
    $MAILCOW_APPS[] = [
        'name' => 'Roundcube',
        'link' => '/rc/',
        'user_link' => '/rc/',
        'hide' => false,
    ];
}
