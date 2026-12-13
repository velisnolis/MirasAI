<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/Gateway.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    $path = \Mirasai\WordPress\Tool\SearchConsole::privateFile();
    if (!$path || ($_SERVER['REQUEST_METHOD'] ?? '')!=='POST'
        || !preg_match('/^Bearer ([a-f0-9]{64})$/D',$_SERVER['HTTP_AUTHORIZATION'] ?? '',$matches)) {
        throw new RuntimeException();
    }
    $registry = json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
    $input = json_decode(file_get_contents('php://input',false,null,0,16385),true,8,JSON_THROW_ON_ERROR);
    $result = Gateway::report($registry,$matches[1],$input);
    if (isset($result['error'])) http_response_code($result['code']==='access_denied' ? 403 : 400);
    echo json_encode($result,JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(403);
    echo '{"error":"Report unavailable."}';
}
