<?php
$user_code = '2023119489';

$ch = curl_init('https://web.bagocitycollege.com/BCCWeb/TPLoginAPI');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query(['txtUserName'=>$user_code,'txtPassword'=>'']),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_TIMEOUT        => 8,
]);
$raw = curl_exec($ch);
curl_close($ch);

echo "RAW RESPONSE:\n";
print_r(json_decode($raw, true));
