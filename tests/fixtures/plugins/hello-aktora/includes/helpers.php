<?php

function hello_aktora_helper()
{
    $items = array_map(function ($n) {
        return $n * 2;
    }, [1, 2]);
    return 'helper:' . implode(',', $items) . ':' . (file_exists(__DIR__ . '/helpers.php') ? 'own-file-ok' : 'own-file-missing');
}
