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
}
