<?php
declare(strict_types=1);

/** Serves a picture uploaded on the operations side (job photos, proofs of delivery, payment proofs) to logged-in staff */
$f = (string)g('f');
if (!preg_match('#^[a-z_]+/[0-9]{8}_[0-9]{6}_[0-9a-f]{8}\.(jpg|png|webp)$#', $f)) {
    http_response_code(404);
    exit('Not found');
}
$path = MB::uploadDir() . '/' . $f;
if (!is_file($path)) {
    http_response_code(404);
    exit('Not found');
}
$type = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($path, PATHINFO_EXTENSION)];
header('Content-Type: ' . $type);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);
