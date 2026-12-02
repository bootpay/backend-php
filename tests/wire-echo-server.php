<?php
/**
 * wire-format 검증용 로컬 echo 서버 라우터 (php -S 로 실행)
 * 받은 요청의 method/uri/헤더/바디를 JSON 으로 되돌려준다 — 외부 API 호출 없이
 * SDK 공통 계층(curl)이 실제로 전송하는 wire 를 검증하는 데 쓴다.
 */
$files = array();
foreach ($_FILES as $field => $info) {
    $files[$field] = $info['name'];
}

$response = array(
    'echo' => true,
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'headers' => function_exists('getallheaders') ? getallheaders() : array(),
    'raw_body' => file_get_contents('php://input'),
    'post' => $_POST,
    'files' => $files
);

// 일부 endpoint 는 실제 응답의 핵심 필드를 흉내낸다 —
// 기존 라이브 테스트(토큰 발급, 필드 존재 검증)가 echo 환경에서도 돌 수 있게.
if (strpos($_SERVER['REQUEST_URI'], 'request/token') !== false) {
    $response['access_token'] = 'echo-test-token';
    $response['expire_in'] = 3600;
    $response['expired_at'] = date('c', time() + 3600);
} elseif (strpos($_SERVER['REQUEST_URI'], 'request/user/token') !== false) {
    $response['user_token'] = 'echo-user-token';
} elseif (preg_match('#/v2/receipt/([^/?]+)#', $_SERVER['REQUEST_URI'], $matches)) {
    $response['receipt_id'] = $matches[1];
}

// 리셀러 서류 원문 내려받기는 바이너리(json_ok · json_no_code 는 200 JSON, bad_gateway 는 502 텍스트), 테스트 데이터 삭제는 빈 본문 200 을 흉내낸다.
// 받은 요청은 임시 파일에 남겨 응답 본문이 없어도 검증할 수 있게 한다.
if (strpos($_SERVER['REQUEST_URI'], '/v2/reseller/') !== false) {
    $recordFile = sys_get_temp_dir() . '/bootpay-wire-echo-' . $_SERVER['SERVER_PORT'] . '.json';
    file_put_contents($recordFile, json_encode($response, JSON_UNESCAPED_UNICODE));
    if (preg_match('#/documents/json_ok#', $_SERVER['REQUEST_URI'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('error_code' => 'NOT_A_FILE', 'message' => 'json'));
        return;
    }
    if (preg_match('#/documents/json_no_code#', $_SERVER['REQUEST_URI'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('message' => '준비 중'), JSON_UNESCAPED_UNICODE);
        return;
    }
    if (preg_match('#/documents/bad_gateway#', $_SERVER['REQUEST_URI'])) {
        http_response_code(502);
        header('Content-Type: text/html');
        echo 'Bad Gateway';
        return;
    }
    if (preg_match('#/documents/missing#', $_SERVER['REQUEST_URI'])) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(array('error_code' => 'PW_BUSINESS_LICENSE_NOT_FOUND', 'message' => 'not found'));
        return;
    }
    if (preg_match('#/documents/[^/?]+#', $_SERVER['REQUEST_URI'])) {
        header('Content-Type: application/pdf');
        header("Content-Disposition: inline; filename=\"license.pdf\"; filename*=UTF-8''%EC%82%AC%EC%97%85%EC%9E%90.pdf");
        echo "%PDF-1.4\x00\xff";
        return;
    }
    if (strpos($_SERVER['REQUEST_URI'], '/v2/reseller/test/seller/') !== false) {
        return;
    }
}

header('Content-Type: application/json');
echo json_encode($response, JSON_UNESCAPED_UNICODE);
