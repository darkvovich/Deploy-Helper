<?php
header('Content-Type: text/plain');
echo "disable_functions:\n";
echo ini_get('disable_functions') ?: '(пусто)';
echo "\n\nПроверка конкретных функций:\n";
foreach (
    [
        'shell_exec',
        'exec',
        'passthru',
        'system',
        'popen',
        'proc_open',
        'escapeshellcmd',
        'escapeshellarg',
        'putenv',
        'mail',
        'fsockopen',
        'curl_init',
        'set_time_limit',
        'gzopen',
        'gzread',
        'gzeof',
        'gzclose',
    ] as $f
) {
    printf("%-18s %s\n", $f, function_exists($f) ? 'ЕСТЬ' : 'НЕТ');
}
// allow_url_fopen — директива php.ini, а не функция
printf("%-18s %s\n", 'allow_url_fopen', ini_get('allow_url_fopen') ? 'ЕСТЬ' : 'НЕТ');
// ZipArchive/PharData — классы, а не функции
foreach (['ZipArchive', 'PharData'] as $c) {
    printf("%-18s %s\n", $c, class_exists($c) ? 'ЕСТЬ' : 'НЕТ');
}
