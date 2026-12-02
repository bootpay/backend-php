<?php

namespace Bootpay\ServerPhp;

/**
 * 부트페이 PG REST API (v2).
 * API 오류(HTTP 4xx/5xx)는 예외가 아니라 error_code · message 를 가진 객체로 돌아온다 — isset($res->error_code) 로 가른다.
 * 예외는 필수값 누락과 네트워크(curl) 오류에서만 난다.
 */
class BootpayApi
{
    static $token = '';
    private static $applicationId = '';
    private static $privateKey = '';
    private static $clientKey = '';
    private static $secretKey = '';
    private static $mode = 'production';
    private static $API_URL = array(
        'development' => 'https://dev-api.bootpay.co.kr/v2',
        'stage' => 'https://stage-api.bootpay.co.kr/v2',
        'production' => 'https://api.bootpay.co.kr/v2'
    );
    private static $postMethods = array('POST', 'PUT');

    /**
     * mode 에 해당하는 base URL 을 돌려준다.
     *
     * 26-08-24: 알 수 없는 mode 는 production 으로 폴백한다 (go · java SDK 와 같은 규칙).
     * 이전에는 $API_URL[$mode] 를 그대로 인덱싱해서 오타 하나에 Warning 이 뜨고 URL 이
     * "/{path}" 로 붕괴, curl errno 3 (URL rejected: No host part in the URL) 이 났다.
     * production 은 display_errors 가 꺼져 있어 Warning 이 보이지 않으므로 mode 와
     * 무관해 보이는 curl 에러만 남았다.
     */
    private static function resolveApiUrl($mode)
    {
        if (is_string($mode) && isset(self::$API_URL[$mode])) {
            return self::$API_URL[$mode];
        }
        // 26-08-24: 알 수 없는 mode 는 production 으로 폴백하되 **조용히 넘어가지 않는다**.
        // 폴백 자체는 go·java SDK 와 같은 규칙이지만, 결제 SDK 에서 'developmnet' 같은
        // 오타가 조용히 production 으로 나가면 실거래가 발생한다. 경고를 남겨 로그에서 잡히게 한다.
        trigger_error(
            sprintf(
                'Bootpay: 알 수 없는 mode "%s" — production 으로 폴백합니다. '
                . 'development / stage / production 중 하나를 지정하세요.',
                is_string($mode) ? $mode : gettype($mode)
            ),
            E_USER_WARNING
        );
        return self::$API_URL['production'];
    }

    private static function requireCredentialPair($first, $second, $firstName, $secondName)
    {
        $hasFirst = strlen((string)$first) > 0;
        $hasSecond = strlen((string)$second) > 0;
        if ($hasFirst !== $hasSecond) {
            throw new \InvalidArgumentException($firstName . '/' . $secondName . '를 함께 입력해주세요.');
        }
        return $hasFirst;
    }

    private static function requireAuthentication()
    {
        $hasClientCredentials = self::requireCredentialPair(self::$clientKey, self::$secretKey, 'client_key', 'secret_key');
        $hasLegacyCredentials = self::requireCredentialPair(self::$applicationId, self::$privateKey, 'application_id', 'private_key');
        if ($hasClientCredentials) return;
        if ($hasLegacyCredentials && strlen(self::$token)) return;
        if ($hasLegacyCredentials) {
            throw new \LogicException('legacy application_id/private_key 인증은 getAccessToken()으로 토큰을 먼저 발급해야 합니다.');
        }
        throw new \InvalidArgumentException('인증 정보가 없습니다. client_key/secret_key 또는 application_id/private_key를 지정하세요.');
    }

    private static function entrypoints($url)
    {
        return implode('/', array(self::resolveApiUrl(self::$mode), $url));
    }

    private static function setHeaders($headers)
    {
        !isset($headers) && $headers = array();
        return implode("\r\n", $headers);
    }

    private static function authorizationHeader()
    {
        if (strlen(self::$clientKey) && strlen(self::$secretKey)) {
            return 'Basic ' . base64_encode(self::$clientKey . ':' . self::$secretKey);
        }
        return strlen(self::$token) ? 'Bearer ' . self::$token : null;
    }

    private static function createHeaders($headers = null)
    {
        !isset($headers) && $headers = array();
        $merged = array_merge($headers, array(
            'Content-Type: application/json',
            'Accept: application/json'
        ));

        $authorization = self::authorizationHeader();
        if (isset($authorization) && strlen($authorization)) {
            $merged[] = 'Authorization: ' . $authorization;
        }

        return $merged;
    }

    private static function request($method, $url, $data = null, $headers = null)
    {
        if ($url !== 'request/token') {
            self::requireAuthentication();
        }
        !isset($headers) && $headers = array();
        $isPost = in_array($method, self::$postMethods);
        $channel = curl_init(self::entrypoints($url));
        curl_setopt($channel, CURLOPT_URL, self::entrypoints($url));
        curl_setopt($channel, CURLOPT_POST, $isPost);
        curl_setopt($channel, CURLOPT_HTTPHEADER, self::createHeaders($headers));
        if ($isPost) {
            curl_setopt($channel, CURLOPT_POSTFIELDS, json_encode($data));
        }
        if (in_array($method, array('DELETE', 'PUT'))) {
            curl_setopt($channel, CURLOPT_CUSTOMREQUEST, $method);
        }
        curl_setopt($channel, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($channel);
        $errno = curl_errno($channel);
        $errMsg = curl_error($channel);
        if ($errno) {
            throw new \Exception('error: ' . $errno . ', msg: ' . $errMsg);
        }
        $json = json_decode(trim($response));
        return $json;
    }

    /**
     * SDK 에 메서드가 없는 엔드포인트 · 필드를 직접 보내는 공개 범용 호출.
     * $url 은 v2 기본 주소 뒤 경로다(예: 'request/subscribe'). 인증 · 공통 헤더는 다른 메서드와 같게 붙는다.
     * @comment_by ehowlsla
     * @param string $method GET · POST · PUT · DELETE
     * @param string $url
     * @param array|null $data POST · PUT 본문
     * @param array|null $headers 추가 헤더 줄 목록 (예: array('Idempotency-Key: ...'))
     * @return object|null 응답 본문
     * @throws \Exception
     */
    public static function callApi($method, $url, $data = null, $headers = null)
    {
        return self::request(strtoupper($method), $url, $data, $headers);
    }

    private static function exception($message)
    {
        throw new \Exception($message);
    }

    public static function setConfiguration($applicationId, $privateKey, $mode = 'production')
    {
        self::requireCredentialPair($applicationId, $privateKey, 'application_id', 'private_key');
        self::$applicationId = $applicationId;
        self::$privateKey = $privateKey;
        self::$clientKey = '';
        self::$secretKey = '';
        self::$token = '';
        self::$mode = $mode;
    }

    public static function setClientKeyConfiguration($clientKey, $secretKey, $mode = 'production')
    {
        self::requireCredentialPair($clientKey, $secretKey, 'client_key', 'secret_key');
        self::$clientKey = $clientKey;
        self::$secretKey = $secretKey;
        self::$applicationId = '';
        self::$privateKey = '';
        self::$token = '';
        self::$mode = $mode;
    }

    /**
     * request access token
     * Comment by GOSOMI
     */
    public static function getAccessToken()
    {
        $hasClientCredentials = self::requireCredentialPair(self::$clientKey, self::$secretKey, 'client_key', 'secret_key');
        $hasLegacyCredentials = self::requireCredentialPair(self::$applicationId, self::$privateKey, 'application_id', 'private_key');
        // client_key/secret_key 인증은 매 요청에 Basic Auth 헤더가 자동 부착된다.
        // request/token 호출이 불필요하므로 합성 응답을 즉시 반환한다.
        if ($hasClientCredentials) {
            self::$token = '';
            $synthetic = new \stdClass();
            $synthetic->access_token = '';
            $synthetic->expire_in = 0;
            return $synthetic;
        }
        if (!$hasLegacyCredentials) {
            throw new \InvalidArgumentException('인증 정보가 없습니다. client_key/secret_key 또는 application_id/private_key를 지정하세요.');
        }

        $response = self::request(
            'POST',
            'request/token',
            array('application_id' => self::$applicationId, 'private_key' => self::$privateKey)
        );
        if ($response && (!isset($response->error_code) || !$response->error_code)) {
            self::$token = $response->access_token;
        }
        return $response;
    }

    /**
     * Lookup Receipt Payment
     * Comment by GOSOMI
     */
    public static function receiptPayment($receiptId)
    {
        return self::request(
            'GET',
            implode('/', array('receipt', $receiptId))
        );
    }

    /**
     * Cancel Payment
     * Comment by GOSOMI
     * @throws \Exception
     */
    public static function cancelPayment($cancelPaymentRequestParameters)
    {
        if (!$cancelPaymentRequestParameters['receipt_id']) {
            return self::exception('receipt_id를 입력해주세요.');
        }
        return self::request(
            'POST',
            'cancel',
            $cancelPaymentRequestParameters
        );
    }

    /**
     * lookup certificate
     * Comment by GOSOMI
     * @date: 2022-04-15
     */
    public static function certificate($receiptId)
    {
        return self::request(
            'GET',
            implode('/', array('certificate', $receiptId))
        );
    }

    /**
     * Confirm Payment
     * Comment by GOSOMI
     */
    public static function confirmPayment($receiptId)
    {
        return self::request(
            'POST',
            'confirm',
            array(
                'receipt_id' => $receiptId
            )
        );
    }

    /**
     * Lookup Subscribe Billing Key
     * Comment by GOSOMI
     */
    public static function lookupSubscribeBillingKey($receiptId)
    {
        return self::request(
            'GET',
            implode('/', array('subscribe', 'billing_key', $receiptId))
        );
    }

    /**
     * Lookup Sequential Billing Key
     * 우선순위(순차) 결제 빌링키 조회
     * @param string $widgetKey
     * @param string $billingKey
     * @param string $userId 조회 대상 회원 ID (서버가 빌링키 소유자 검증에 사용한다)
     */
    public static function lookupSequentialBillingKey($widgetKey, $billingKey, $userId)
    {
        // RFC3986 인코딩 — NodeJS SDK 의 encodeURIComponent 와 동일한 wire 포맷 (공백을 + 가 아닌 %20 으로)
        return self::request(
            'GET',
            'subscribe/sequential_billing_key/' . $billingKey . '?' . http_build_query(array(
                'widget_key' => $widgetKey,
                'user_id' => $userId
            ), '', '&', PHP_QUERY_RFC3986)
        );
    }

    /**
     * Request Billing Key
     * Comment by GOSOMI
     * @throws \Exception
     */
    public static function requestSubscribeBillingKey($requestBillingKeyParameters)
    {
        if (!$requestBillingKeyParameters['pg']) {
            return self::exception('PG Symbol을 입력해주세요.');
        }
        if (!$requestBillingKeyParameters['subscription_id']) {
            return self::exception('가맹점에서 설정한 고유 자동결제 ID를 입력해주세요.');
        }
        if (!$requestBillingKeyParameters['order_name']) {
            return self::exception('자동결제 주문명을 입력해주세요.');
        }
        if (!$requestBillingKeyParameters['card_no']) {
            return self::exception('카드번호를 입력해주세요.');
        }
        if (!$requestBillingKeyParameters['card_pw']) {
            return self::exception('카드 비밀번호 앞 2자리를 입력해주세요.');
        }
        if (!$requestBillingKeyParameters['card_identity_no']) {
            return self::exception('카드 소유주 생년월일 6자리 혹은 사업자번호를 입력해주세요.');
        }
        if (!$requestBillingKeyParameters['card_expire_year']) {
            return self::exception('카드 만료 년도를 입력해주세요.');
        }
        if (!$requestBillingKeyParameters['card_expire_month']) {
            return self::exception('카드 만료 월을 입력해주세요.');
        }
        return self::request(
            'POST',
            'request/subscribe',
            $requestBillingKeyParameters
        );
    }

    /**
     * Request Subscribe Card Payment
     * Comment by GOSOMI
     * @throws \Exception
     */
    public static function requestSubscribeCardPayment($subscriptionCardRequestParameters)
    {
        if (!$subscriptionCardRequestParameters['billing_key']) {
            return self::exception('빌링키를 입력해주세요.');
        }
        if (!$subscriptionCardRequestParameters['order_name']) {
            return self::exception('자동결제할 상품명을 입력해주세요.');
        }
        if (!$subscriptionCardRequestParameters['price']) {
            return self::exception('자동결제 금액을 입력해주세요.');
        }
        if (!$subscriptionCardRequestParameters['order_id']) {
            return self::exception('자동결제할 가맹점 고유 주문번호를 입력해주세요.');
        }
        return self::request(
            'POST',
            'subscribe/payment',
            $subscriptionCardRequestParameters
        );
    }

    /**
     * Destroy Billing Key
     * Comment by GOSOMI
     */
    public static function destroyBillingKey($billing_key)
    {
        return self::request(
            'DELETE',
            implode('/', array('subscribe', 'billing_key', $billing_key))
        );
    }

    /**
     * Request User Token
     * Comment by GOSOMI
     * @throws \Exception
     */
    public static function requestUserToken($userTokenParameters)
    {
        if (!$userTokenParameters['user_id']) {
            return self::exception('회원 아이디를 반드시 입력해주세요.');
        }
        return self::request(
            'POST',
            'request/user/token',
            $userTokenParameters
        );
    }

    /**
     * Subscribe Payment Reserve
     * Comment by GOSOMI
     * @throws \Exception
     */
    public static function subscribePaymentReserve($reserveParameters)
    {
        if (!$reserveParameters['billing_key']) {
            return self::exception('예약 자동결제 사용할 빌링키를 입력해주세요.');
        }
        if (!$reserveParameters['reserve_execute_at']) {
            return self::exception('예약 자동결제를 실행할예정 시간을 입력해주세요.');
        }
        return self::request(
            'POST',
            'subscribe/payment/reserve',
            $reserveParameters
        );
    }

    /**
     * Cancel Subscribe Reserve
     * Comment by GOSOMI
     * @throws \Exception
     */
    public static function cancelSubscribeReserve($reserveId)
    {
        return self::request(
            'DELETE',
            'subscribe/payment/reserve/' . $reserveId
        );
    }

    /**
     * Shipping Start
     * Comment by GOSOMI
     * @date: 2022-06-15
     * @throws \Exception
     */
    public static function shippingStart($shippingParameters)
    {
        return self::request(
            'PUT',
            'escrow/shipping/start/' . $shippingParameters['receipt_id'],
            $shippingParameters
        );
    }

    /**
     * Request Subscribe Payment
     * @throws \Exception
     */
    public static function requestSubscribePayment($subscribePaymentParameters)
    {
        if (!$subscribePaymentParameters['billing_key']) {
            return self::exception('빌링키를 입력해주세요.');
        }
        if (!$subscribePaymentParameters['order_name']) {
            return self::exception('자동결제할 상품명을 입력해주세요.');
        }
        if (!$subscribePaymentParameters['price']) {
            return self::exception('자동결제 금액을 입력해주세요.');
        }
        if (!$subscribePaymentParameters['order_id']) {
            return self::exception('자동결제할 가맹점 고유 주문번호를 입력해주세요.');
        }
        return self::request(
            'POST',
            'subscribe/payment',
            $subscribePaymentParameters
        );
    }

    /**
     * Request Subscribe Automatic Transfer Billing Key
     * @throws \Exception
     */
    public static function requestSubscribeAutomaticTransferBillingKey($params)
    {
        // identity_name 이 없으면 예전 이름 username 을 사용한다
        if (empty($params['identity_name']) && !empty($params['username'])) {
            $params['identity_name'] = $params['username'];
        }
        unset($params['username']);
        return self::request(
            'POST',
            'request/subscribe/automatic-transfer',
            $params
        );
    }

    /**
     * Publish Automatic Transfer Billing Key
     * @throws \Exception
     */
    public static function publishAutomaticTransferBillingKey($receiptId)
    {
        return self::request(
            'POST',
            'request/subscribe/automatic-transfer/publish',
            array(
                'receipt_id' => $receiptId
            )
        );
    }

    /**
     * Lookup Automatic Transfer Billing Key (PG 상태 동기화)
     * @throws \Exception
     */
    public static function lookupAutomaticTransferBillingKey($receiptId)
    {
        return self::request(
            'GET',
            'request/subscribe/automatic-transfer/' . $receiptId
        );
    }

    /**
     * Lookup Billing Key
     */
    public static function lookupBillingKey($billingKey)
    {
        return self::request(
            'GET',
            implode('/', array('billing_key', $billingKey))
        );
    }

    /**
     * Subscribe Payment Reserve Lookup
     */
    public static function subscribePaymentReserveLookup($reserveId)
    {
        return self::request(
            'GET',
            'subscribe/payment/reserve/' . $reserveId
        );
    }

    /**
     * Request Authentication
     * @throws \Exception
     */
    public static function requestAuthentication($params)
    {
        return self::request(
            'POST',
            'request/authentication',
            $params
        );
    }

    /**
     * Confirm Authentication
     * @throws \Exception
     */
    public static function confirmAuthentication($receiptId, $otp = null)
    {
        $data = array(
            'receipt_id' => $receiptId
        );
        if ($otp !== null) {
            $data['otp'] = $otp;
        }
        return self::request(
            'POST',
            'authenticate/confirm',
            $data
        );
    }

    /**
     * Realarm Authentication
     * @throws \Exception
     */
    public static function realarmAuthentication($receiptId)
    {
        return self::request(
            'POST',
            'authenticate/realarm',
            array(
                'receipt_id' => $receiptId
            )
        );
    }

    /**
     * Cash Receipt Publish On Receipt
     * @throws \Exception
     */
    public static function cashReceiptPublishOnReceipt($params)
    {
        return self::request(
            'POST',
            'request/receipt/cash/publish',
            $params
        );
    }

    /**
     * Cash Receipt Cancel On Receipt
     * @throws \Exception
     */
    public static function cashReceiptCancelOnReceipt($receiptId, $params = array())
    {
        $url = 'request/receipt/cash/cancel/' . $receiptId;
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }
        return self::request(
            'DELETE',
            $url
        );
    }

    /**
     * Request Cash Receipt
     *
     * `pg` 는 선택 파라미터다. 생략하면 `pg: null` 로 전송되어 가맹점에 설정된 기본 PG 로 발행된다.
     * 명시적으로 `null` 을 넘긴 경우도 동일하게 기본 PG 로 처리된다.
     *
     * @throws \Exception
     */
    public static function requestCashReceipt($params)
    {
        $params = (array)$params;
        // Ruby SDK(request_cash_receipt) 와 동일하게 pg 키는 항상 payload 에 실린다.
        if (!array_key_exists('pg', $params)) {
            $params['pg'] = null;
        }
        return self::request(
            'POST',
            'request/cash/receipt',
            $params
        );
    }

    /**
     * Cancel Cash Receipt
     * @throws \Exception
     */
    public static function cancelCashReceipt($receiptId, $params = array())
    {
        $url = 'request/cash/receipt/' . $receiptId;
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }
        return self::request(
            'DELETE',
            $url
        );
    }

    /**
     * Get User Wallets
     *
     * @deprecated 다음 메이저 버전에서 제거 예정. wallet 엔드포인트는 폐기 예정이며,
     *             결제는 Request::PaymentController#create 의 wallet_id + user_token 으로 처리됩니다.
     */
    public static function getUserWallets($userId, $sandbox = false)
    {
        @trigger_error(
            'BootpayApi::getUserWallets() is deprecated and will be removed in a future major version.',
            E_USER_DEPRECATED
        );
        $sandboxStr = $sandbox ? 'true' : 'false';
        $url = 'wallet?' . http_build_query(array(
            'user_id' => $userId,
            'sandbox' => $sandboxStr
        ));
        return self::request(
            'GET',
            $url
        );
    }

    /**
     * Request Wallet Payment
     *
     * @deprecated 다음 메이저 버전에서 제거 예정. wallet 엔드포인트는 폐기 예정이며,
     *             결제는 wallet_id + user_token 흐름으로 전환하세요.
     * @throws \Exception
     */
    public static function requestWalletPayment($params)
    {
        @trigger_error(
            'BootpayApi::requestWalletPayment() is deprecated and will be removed in a future major version.',
            E_USER_DEPRECATED
        );
        if (!$params['user_id']) {
            return self::exception('사용자 아이디를 입력해주세요.');
        }
        if (!$params['order_name']) {
            return self::exception('주문명을 입력해주세요.');
        }
        if (!$params['price']) {
            return self::exception('결제 금액을 입력해주세요.');
        }
        if (!$params['order_id']) {
            return self::exception('가맹점 고유 주문번호를 입력해주세요.');
        }
        return self::request(
            'POST',
            'wallet/payment',
            $params
        );
    }

    /*
     * 마켓플레이스(리셀러) API — /v2/reseller/*
     * 리셀러 본인의 client_key/secret_key(setClientKeyConfiguration)로 부른다. 하위 가맹점 키로는 부르지 않는다.
     * 배열 인자는 넘긴 키만 보낸다(null 은 null 로). 가맹점 생성 · 프로젝트 생성은 10초 가까이 걸릴 수 있다.
     * @comment_by ehowlsla
     */

    /**
     * 리셀러 메서드의 필수값 검사. 빠지면 요청을 보내지 않고 InvalidArgumentException 을 던진다.
     */
    private static function resellerRequire($name, $value)
    {
        if (!isset($value) || is_array($value) || is_object($value) || strlen(trim((string)$value)) === 0) {
            throw new \InvalidArgumentException($name . '를 입력해주세요.');
        }
    }

    private static function resellerSegment($name, $value)
    {
        self::resellerRequire($name, $value);
        return rawurlencode((string)$value);
    }

    /**
     * 웹훅 url 은 키가 있어야 하고 null 이면 안 된다. 빈 문자열은 「끄기」라 그대로 보낸다.
     */
    private static function resellerRequireWebhookUrl($params)
    {
        if (!array_key_exists('url', $params) || $params['url'] === null) {
            throw new \InvalidArgumentException('url을 입력해주세요. 웹훅을 끄려면 빈 문자열을 넘깁니다.');
        }
    }

    /**
     * 본문을 JSON 객체로 만든다. PHP 빈 배열은 [] 로 나가므로, 문서상 객체인 칸($objectKeys)과
     * 목록 원소 안의 객체 칸($nested: 목록 키 => 객체 칸들)이 비어 있으면 {} 로 바꾼다.
     */
    private static function resellerBody($params, $objectKeys = array(), $nested = array())
    {
        $params = (array)$params;
        foreach ($objectKeys as $key) {
            if (isset($params[$key]) && $params[$key] === array()) {
                $params[$key] = new \stdClass();
            }
        }
        foreach ($nested as $listKey => $keys) {
            if (isset($params[$listKey]) && is_array($params[$listKey])) {
                foreach ($params[$listKey] as $index => $item) {
                    if (is_array($item)) {
                        $params[$listKey][$index] = self::resellerBody($item, $keys);
                    }
                }
            }
        }
        return (object)$params;
    }

    /**
     * 리셀러 전용 요청 — GET · DELETE 는 본문을 싣지 않고, PATCH · 빈 본문 200 · 바이너리 응답을 다룬다.
     * 공통 request 는 그대로 둔다.
     */
    private static function resellerRequest($method, $url, $query = null, $data = null, $headers = null, $binary = false)
    {
        self::requireAuthentication();
        if (!empty($query)) {
            $query = array_filter((array)$query, function ($value) {
                return $value !== null && $value !== '' && $value !== array();
            });
            if (!empty($query)) {
                $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
        }
        $headers = isset($headers) ? $headers : array();
        if ($binary) {
            $headers[] = 'Accept: */*';
        }
        // GET · DELETE 는 본문 없음. 나머지는 본문이 없어도 '' 를 실어 Content-Length: 0 을 보낸다.
        $body = null;
        if (!in_array($method, array('GET', 'DELETE'))) {
            $body = $data === null ? '' : json_encode($data);
            if ($body === false) {
                throw new \InvalidArgumentException('요청 본문을 JSON 으로 만들 수 없습니다: ' . json_last_error_msg());
            }
        }
        $responseHeaders = array();
        $channel = curl_init(self::entrypoints($url));
        curl_setopt($channel, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($channel, CURLOPT_HTTPHEADER, self::resellerHeaders($headers));
        if ($body !== null) {
            curl_setopt($channel, CURLOPT_POSTFIELDS, $body);
        }
        curl_setopt($channel, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($channel, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$responseHeaders) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        });
        $response = curl_exec($channel);
        $errno = curl_errno($channel);
        $errMsg = curl_error($channel);
        if ($errno) {
            throw new \Exception('error: ' . $errno . ', msg: ' . $errMsg);
        }
        $status = (int)curl_getinfo($channel, CURLINFO_HTTP_CODE);
        $contentType = isset($responseHeaders['content-type']) ? $responseHeaders['content-type'] : '';
        if ($binary && $status >= 200 && $status < 300 && stripos($contentType, 'json') === false) {
            $file = new \stdClass();
            $file->data = $response;
            $file->content_type = $contentType;
            $file->filename = self::resellerFilename(
                isset($responseHeaders['content-disposition']) ? $responseHeaders['content-disposition'] : ''
            );
            return $file;
        }
        if ($binary) {
            return self::resellerBinaryError($response);
        }
        if (strlen(trim((string)$response)) === 0) {
            return new \stdClass();
        }
        return json_decode(trim($response));
    }

    /**
     * 내려받기가 파일이 아니면(2xx JSON · 실패) 오류 객체로 돌려준다. error_code 가 없으면 -100 을 붙인다.
     */
    private static function resellerBinaryError($response)
    {
        $text = trim((string)$response);
        $error = strlen($text) ? json_decode($text) : null;
        if (!is_object($error)) {
            $error = new \stdClass();
            $error->message = strlen($text) ? $text : 'Empty error response from Bootpay Server';
        }
        if (!isset($error->error_code)) {
            $error->error_code = -100;
        }
        return $error;
    }

    /**
     * 공통 헤더에 추가 헤더를 합친다. 같은 이름(Accept 등)은 추가 헤더가 이긴다.
     */
    private static function resellerHeaders($headers)
    {
        $names = array();
        foreach ($headers as $line) {
            $names[] = strtolower(trim(strtok($line, ':')));
        }
        $merged = $headers;
        foreach (self::createHeaders() as $line) {
            if (!in_array(strtolower(trim(strtok($line, ':'))), $names)) {
                $merged[] = $line;
            }
        }
        return $merged;
    }

    private static function resellerFilename($disposition)
    {
        if (preg_match("/filename\\*\\s*=\\s*[^']*'[^']*'([^;]+)/i", $disposition, $matches)) {
            return rawurldecode(trim($matches[1]));
        }
        if (preg_match('/filename\s*=\s*"([^"]*)"/i', $disposition, $matches)) {
            return $matches[1];
        }
        if (preg_match('/filename\s*=\s*([^;]+)/i', $disposition, $matches)) {
            return trim($matches[1]);
        }
        return null;
    }

    /**
     * 하위 가맹점 + 기본 프로젝트 + 첫 결제수단 생성 (POST reseller/seller)
     * @param array $params primary_key · company_name · email 필수, project · resources 등 선택
     */
    public static function createSeller($params)
    {
        return self::resellerRequest('POST', 'reseller/seller', null, self::resellerBody($params, array('project'), array('resources' => array('resource'))));
    }

    /**
     * 하위 가맹점 목록 (GET reseller/seller)
     * @param array $params page · limit
     */
    public static function listSellers($params = array())
    {
        return self::resellerRequest('GET', 'reseller/seller', $params);
    }

    /**
     * 하위 가맹점 조회 (GET reseller/seller/:provider_id)
     */
    public static function lookupSeller($providerId)
    {
        return self::resellerRequest('GET', 'reseller/seller/' . self::resellerSegment('provider_id', $providerId));
    }

    /**
     * 하위 가맹점 정보 수정 (PUT reseller/seller/:provider_id) — 넘긴 키만 바뀐다. null · '' 은 그 값을 비운다.
     */
    public static function updateSeller($providerId, $params)
    {
        return self::resellerRequest('PUT', 'reseller/seller/' . self::resellerSegment('provider_id', $providerId), null, (object)$params);
    }

    /**
     * 리셀러 본인 계약 · 웹훅 · 프로젝트 키 조회 (GET reseller/me)
     */
    public static function lookupResellerMe()
    {
        return self::resellerRequest('GET', 'reseller/me');
    }

    /**
     * 하위 가맹점의 프로젝트 목록 (GET reseller/seller/app)
     * @param array $params provider_id 필수, page · limit 선택
     */
    public static function listSellerApps($params)
    {
        $params = (array)$params;
        self::resellerRequire('provider_id', isset($params['provider_id']) ? $params['provider_id'] : null);
        return self::resellerRequest('GET', 'reseller/seller/app', $params);
    }

    /**
     * 프로젝트 조회 (GET reseller/seller/app/:app_id)
     */
    public static function lookupSellerApp($appId)
    {
        return self::resellerRequest('GET', 'reseller/seller/app/' . self::resellerSegment('app_id', $appId));
    }

    /**
     * 하위 가맹점에 프로젝트 생성 (POST reseller/seller/app) — 넘기지 않은 값은 서버 기본값(기본프로젝트 · KRW · 비실물 · Asia/Seoul)
     */
    public static function createSellerApp($params)
    {
        return self::resellerRequest('POST', 'reseller/seller/app', null, self::resellerBody($params, array(), array('resources' => array('resource'))));
    }

    /**
     * 커머스 프로젝트 연결 재시도 (PUT reseller/seller/app/commerce/:app_id) — 본문 없음, 멱등
     */
    public static function retrySellerAppCommerce($appId)
    {
        return self::resellerRequest('PUT', 'reseller/seller/app/commerce/' . self::resellerSegment('app_id', $appId));
    }

    /**
     * 하위 프로젝트 커머스 웹훅 조회 (GET reseller/seller/app/commerce/:app_id/webhook)
     */
    public static function lookupCommerceWebhook($appId)
    {
        return self::resellerRequest('GET', 'reseller/seller/app/commerce/' . self::resellerSegment('app_id', $appId) . '/webhook');
    }

    /**
     * 하위 프로젝트 커머스 웹훅 설정 (PUT …/webhook)
     * @param array $params url 필수('' 이면 끈다), events 선택
     */
    public static function updateCommerceWebhook($appId, $params)
    {
        $params = (array)$params;
        self::resellerRequireWebhookUrl($params);
        return self::resellerRequest('PUT', 'reseller/seller/app/commerce/' . self::resellerSegment('app_id', $appId) . '/webhook', null, self::resellerBody($params));
    }

    /**
     * 프로젝트 결제수단 목록 · 잠금 상태 (GET reseller/seller/app/:app_id/payment-methods)
     */
    public static function listSellerAppPaymentMethods($appId)
    {
        return self::resellerRequest('GET', 'reseller/seller/app/' . self::resellerSegment('app_id', $appId) . '/payment-methods');
    }

    /**
     * 붙일 수 있는 PG · 결제수단 · 필요한 키 (GET reseller/pgs)
     * @param string|null $pg 주면 그 PG 만
     */
    public static function listPgs($pg = null)
    {
        return self::resellerRequest('GET', 'reseller/pgs', array('pg' => $pg));
    }

    /**
     * 리셀러 결제 설정 잠금 (PUT reseller/seller/app/:app_id/payment-lock)
     */
    public static function updateSellerAppPaymentLock($appId, $locked)
    {
        return self::resellerRequest('PUT', 'reseller/seller/app/' . self::resellerSegment('app_id', $appId) . '/payment-lock', null, array('locked' => (bool)$locked));
    }

    /**
     * 알림톡 이용료 선불 잔액 · 대납 현황 (GET reseller/billing)
     * @param array $params s_at · e_at · page · limit
     */
    public static function lookupResellerBilling($params = array())
    {
        return self::resellerRequest('GET', 'reseller/billing', $params);
    }

    /**
     * 프로젝트의 PG · 커머스 키 목록 (GET reseller/seller/app/key-chain/:app_id)
     */
    public static function listSellerAppKeyChains($appId)
    {
        return self::resellerRequest('GET', 'reseller/seller/app/key-chain/' . self::resellerSegment('app_id', $appId));
    }

    /**
     * 키 발급 (POST reseller/seller/app/key-chain) — 응답 secret_key 는 이때만 평문
     * @param array $params app_id · target · name 필수, is_supervisor · api_scopes · expires_at 선택
     */
    public static function createSellerAppKeyChain($params)
    {
        return self::resellerRequest('POST', 'reseller/seller/app/key-chain', null, self::resellerBody($params));
    }

    /**
     * 키 폐기 (DELETE reseller/seller/app/key-chain/:key_chain_id?app_id=&target=)
     */
    public static function revokeSellerAppKeyChain($keyChainId, $appId, $target)
    {
        $segment = self::resellerSegment('key_chain_id', $keyChainId);
        self::resellerRequire('app_id', $appId);
        self::resellerRequire('target', $target);
        return self::resellerRequest(
            'DELETE',
            'reseller/seller/app/key-chain/' . $segment,
            array('app_id' => $appId, 'target' => $target)
        );
    }

    /**
     * 키에 줄 수 있는 범위 목록 (GET reseller/scopes) — target: pg · commerce
     */
    public static function listKeyChainScopes($target)
    {
        self::resellerRequire('target', $target);
        return self::resellerRequest('GET', 'reseller/scopes', array('target' => $target));
    }

    /**
     * 키 재발급 (POST reseller/seller/app/keys/reissue) — 기존 키는 바로 막힌다
     */
    public static function reissueSellerAppKeys($appId, $target)
    {
        self::resellerRequire('app_id', $appId);
        self::resellerRequire('target', $target);
        return self::resellerRequest('POST', 'reseller/seller/app/keys/reissue', null, array('app_id' => $appId, 'target' => $target));
    }

    /**
     * 결제수단 붙이기 · 키 교체 · 켜고 끄기 (PATCH reseller/seller/app/resource/:app_id)
     * 같은 pg+method 의 resource 는 통째로 덮어쓴다 — 필수 키를 전부 함께 보낸다.
     */
    public static function updateSellerPaymentResources($appId, $resources)
    {
        return self::resellerRequest('PATCH', 'reseller/seller/app/resource/' . self::resellerSegment('app_id', $appId), null,
            self::resellerBody(array('resources' => $resources), array(), array('resources' => array('resource'))));
    }

    /**
     * 하위 프로젝트 멤버 초대 (POST reseller/invite)
     * @param array $params app_id · email 필수, level · provider_level 선택. invite_type 은 보내지 않는다.
     */
    public static function memberInvite($params)
    {
        return self::resellerRequest('POST', 'reseller/invite', null, self::resellerBody($params));
    }

    /**
     * 등록 폼 세션 (POST reseller/seller/:provider_id/onboarding/session) — 응답 token 은 이때만 온다
     */
    public static function createOnboardingSession($providerId, $params)
    {
        return self::resellerRequest('POST', 'reseller/seller/' . self::resellerSegment('provider_id', $providerId) . '/onboarding/session', null,
            self::resellerBody($params, array('prefill', 'brand')));
    }

    /**
     * 신청서 목록 (GET reseller/seller/:provider_id/onboarding) — onboardingId 를 주면 그 1건만
     */
    public static function listSellerOnboardings($providerId, $onboardingId = null)
    {
        return self::resellerRequest('GET', 'reseller/seller/' . self::resellerSegment('provider_id', $providerId) . '/onboarding', array('onboarding_id' => $onboardingId));
    }

    /**
     * 화면 없이 PG 신청서 접수 (POST reseller/seller/:provider_id/onboarding)
     * @param string|null $idempotencyKey Idempotency-Key 헤더
     */
    public static function submitSellerOnboarding($providerId, $params, $idempotencyKey = null)
    {
        if (preg_match('/[\r\n]/', (string)$idempotencyKey)) {
            throw new \InvalidArgumentException('idempotency_key 에 줄바꿈 문자를 넣을 수 없습니다.');
        }
        $headers = strlen((string)$idempotencyKey) ? array('Idempotency-Key: ' . $idempotencyKey) : null;
        return self::resellerRequest('POST', 'reseller/seller/' . self::resellerSegment('provider_id', $providerId) . '/onboarding', null,
            self::resellerBody($params, array('business_license'), array('agreements' => array('signer'))), $headers);
    }

    /**
     * 신청서 보완 · 재제출 (PUT reseller/seller/:provider_id/onboarding/:onboarding_id) — 보낸 칸만 바뀐다. agreements 는 다시 받아 보낸다.
     */
    public static function updateSellerOnboarding($providerId, $onboardingId, $params)
    {
        return self::resellerRequest(
            'PUT',
            'reseller/seller/' . self::resellerSegment('provider_id', $providerId) . '/onboarding/' . self::resellerSegment('onboarding_id', $onboardingId),
            null,
            self::resellerBody($params, array('business_license'), array('agreements' => array('signer')))
        );
    }

    /**
     * 사업자등록증 업로드 허가 (POST reseller/seller/:provider_id/files/grant) — 업로드는 응답 upload_url 로 따로 한다
     * @param array $params kind 필수(business_license), app_id 선택
     */
    public static function createSellerFileGrant($providerId, $params)
    {
        return self::resellerRequest('POST', 'reseller/seller/' . self::resellerSegment('provider_id', $providerId) . '/files/grant', null, self::resellerBody($params));
    }

    /**
     * 동의 받을 약관 (GET reseller/agreements) — 응답은 최상위 배열이다
     * @param array|string|null $codes 약관 코드 배열 또는 쉼표 문자열
     */
    public static function listAgreements($codes = null)
    {
        if (is_array($codes)) {
            $codes = implode(',', array_filter($codes, function ($code) {
                return $code !== null && $code !== '';
            }));
        }
        return self::resellerRequest('GET', 'reseller/agreements', array('codes' => $codes));
    }

    /**
     * 신청서에 받은 서류 목록 (GET …/onboarding/:onboarding_id/documents)
     */
    public static function listOnboardingDocuments($providerId, $onboardingId)
    {
        return self::resellerRequest(
            'GET',
            'reseller/seller/' . self::resellerSegment('provider_id', $providerId) . '/onboarding/' . self::resellerSegment('onboarding_id', $onboardingId) . '/documents'
        );
    }

    /**
     * 서류 원문 내려받기 (GET …/documents/:kind)
     * 성공이면 data(바이트) · content_type · filename 을 가진 객체, 실패면 error_code 객체다.
     * 2xx 라도 Content-Type 이 JSON 이면 파일이 아니라 오류 응답(JSON 객체)으로 돌려준다. error_code 가 없으면 -100.
     */
    public static function downloadOnboardingDocument($providerId, $onboardingId, $kind)
    {
        return self::resellerRequest(
            'GET',
            'reseller/seller/' . self::resellerSegment('provider_id', $providerId) . '/onboarding/' . self::resellerSegment('onboarding_id', $onboardingId)
            . '/documents/' . self::resellerSegment('kind', $kind),
            null,
            null,
            null,
            true
        );
    }

    /**
     * 리셀러 웹훅 설정 조회 (GET reseller/webhook)
     */
    public static function lookupResellerWebhook()
    {
        return self::resellerRequest('GET', 'reseller/webhook');
    }

    /**
     * 리셀러 웹훅 설정 (PUT reseller/webhook) — 보낸 값으로 전체를 바꾼다. 비밀만 바꿀 때도 지금 url · events 를 함께 보낸다.
     * @param array $params url 필수('' 이면 끈다), events · rotate_secret 선택
     */
    public static function updateResellerWebhook($params)
    {
        $params = (array)$params;
        self::resellerRequireWebhookUrl($params);
        return self::resellerRequest('PUT', 'reseller/webhook', null, self::resellerBody($params));
    }

    /**
     * 리셀러 알림톡 채널을 하위 프로젝트(1~20개)에 연결 (POST reseller/alimtalk/channel/link)
     */
    public static function linkAlimtalkChannel($kspId, $appIds)
    {
        return self::resellerRequest('POST', 'reseller/alimtalk/channel/link', null, array('ksp_id' => $kspId, 'app_ids' => array_values((array)$appIds)));
    }

    /**
     * 테스트로 만든 하위 가맹점 삭제 (DELETE reseller/test/seller/:provider_id) — 개발 환경 전용, 전체 권한 키만.
     * 성공 본문이 비어 있어 빈 객체를 돌려준다.
     */
    public static function testDestroyProvider($providerId)
    {
        return self::resellerRequest('DELETE', 'reseller/test/seller/' . self::resellerSegment('provider_id', $providerId));
    }
}
