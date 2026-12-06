<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/AV1.php';
}

$options = getopt("f:");

function usage() {
    fprintf(STDERR, "Usage: php av1rebuild.php -f <av1_file>\n");
    fprintf(STDERR, "ex) php av1rebuild.php -f test.ivf > out.ivf\n");
}

if (isset($options['f']) === false) {
    usage();
    exit(1);
}
$filename = $options['f'];

if ($filename === "-") {
    $filename = "php://stdin";
} else if (is_readable($filename) === false) {
    usage();
    exit(1);
}

$av1data = file_get_contents($filename);

$av1 = new IO_AV1();
try {
    $av1->parse($av1data);
    $out = $av1->build();
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
echo $out;
