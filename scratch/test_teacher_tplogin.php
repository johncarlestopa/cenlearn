<?php
$ch = curl_init('https://web.bagocitycollege.com/BCCWeb/TPLoginAPI');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query(['txtUserName'=>'p005','txtPassword'=>'']),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_TIMEOUT        => 8,
]);
$raw = curl_exec($ch);
curl_close($ch);
echo "p005 response: $raw\n";

$ch2 = curl_init('https://web.bagocitycollege.com/BCCWeb/TPLoginAPI');
curl_setopt_array($ch2, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query(['txtUserName'=>'p060','txtPassword'=>'']),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_TIMEOUT        => 8,
]);
$raw2 = curl_exec($ch2);
curl_close($ch2);
echo "p060 response: $raw2\n";
