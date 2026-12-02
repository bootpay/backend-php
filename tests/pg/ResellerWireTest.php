<?php

namespace Bootpay\ServerPhp\Test\Pg;

use Bootpay\ServerPhp\BootpayApi;
use Bootpay\ServerPhp\Test\WireEchoTestCase;
use ReflectionProperty;

require_once __DIR__ . '/../WireEchoTestCase.php';

/**
 * 마켓플레이스(리셀러) 34개 메서드의 wire — 로컬 echo 서버 사용, 외부 호출 없음.
 * echo 서버가 받은 요청은 임시 파일에도 남아 응답 본문이 없는 요청도 검증한다.
 */
class ResellerWireTest extends WireEchoTestCase
{
    /** @var array 원본 API_URL (테스트 후 복원) */
    private static $originalApiUrl;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $prop = self::apiUrlProperty();
        self::$originalApiUrl = $prop->getValue();
        $redirected = self::$originalApiUrl;
        $redirected['development'] = self::echoServerUrl('/v2');
        $prop->setValue(null, $redirected);
    }

    public static function tearDownAfterClass(): void
    {
        self::apiUrlProperty()->setValue(null, self::$originalApiUrl);
        @unlink(self::recordFile());
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        BootpayApi::setClientKeyConfiguration('ck', 'sk', 'development');
        @unlink(self::recordFile());
    }

    private static function apiUrlProperty()
    {
        $prop = new ReflectionProperty(BootpayApi::class, 'API_URL');
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        return $prop;
    }

    private static function recordFile()
    {
        return sys_get_temp_dir() . '/bootpay-wire-echo-' . self::$serverPort . '.json';
    }

    private static function lastRequest()
    {
        return json_decode(file_get_contents(self::recordFile()));
    }

    public static function resellerCases()
    {
        // [호출, HTTP 메서드, 경로+쿼리, 본문(null 이면 본문 없음), 추가 헤더]
        return array(
            'createSeller' => array(function () {
                return BootpayApi::createSeller(array('primary_key' => 'pk', 'company_name' => '회사', 'email' => 'a@b.com', 'project' => array('name' => '프로젝트')));
            }, 'POST', '/v2/reseller/seller', array('primary_key' => 'pk', 'company_name' => '회사', 'email' => 'a@b.com', 'project' => array('name' => '프로젝트'))),
            'listSellers' => array(function () {
                return BootpayApi::listSellers(array('page' => 2, 'limit' => 50));
            }, 'GET', '/v2/reseller/seller?page=2&limit=50', null),
            'lookupSeller' => array(function () {
                return BootpayApi::lookupSeller('p 1');
            }, 'GET', '/v2/reseller/seller/p%201', null),
            'updateSeller' => array(function () {
                return BootpayApi::updateSeller('p1', array('company_name' => '새 상호', 'biz_email' => null));
            }, 'PUT', '/v2/reseller/seller/p1', array('company_name' => '새 상호', 'biz_email' => null)),
            'lookupResellerMe' => array(function () {
                return BootpayApi::lookupResellerMe();
            }, 'GET', '/v2/reseller/me', null),
            'listSellerApps' => array(function () {
                return BootpayApi::listSellerApps(array('provider_id' => 'p1', 'limit' => 10));
            }, 'GET', '/v2/reseller/seller/app?provider_id=p1&limit=10', null),
            'lookupSellerApp' => array(function () {
                return BootpayApi::lookupSellerApp('a1');
            }, 'GET', '/v2/reseller/seller/app/a1', null),
            'createSellerApp' => array(function () {
                return BootpayApi::createSellerApp(array('provider_id' => 'p1'));
            }, 'POST', '/v2/reseller/seller/app', array('provider_id' => 'p1')),
            'retrySellerAppCommerce' => array(function () {
                return BootpayApi::retrySellerAppCommerce('a1');
            }, 'PUT', '/v2/reseller/seller/app/commerce/a1', null),
            'lookupCommerceWebhook' => array(function () {
                return BootpayApi::lookupCommerceWebhook('a1');
            }, 'GET', '/v2/reseller/seller/app/commerce/a1/webhook', null),
            'updateCommerceWebhook' => array(function () {
                return BootpayApi::updateCommerceWebhook('a1', array('url' => ''));
            }, 'PUT', '/v2/reseller/seller/app/commerce/a1/webhook', array('url' => '')),
            'listSellerAppPaymentMethods' => array(function () {
                return BootpayApi::listSellerAppPaymentMethods('a1');
            }, 'GET', '/v2/reseller/seller/app/a1/payment-methods', null),
            'listPgs' => array(function () {
                return BootpayApi::listPgs('nicepay');
            }, 'GET', '/v2/reseller/pgs?pg=nicepay', null),
            'updateSellerAppPaymentLock' => array(function () {
                return BootpayApi::updateSellerAppPaymentLock('a1', false);
            }, 'PUT', '/v2/reseller/seller/app/a1/payment-lock', array('locked' => false)),
            'lookupResellerBilling' => array(function () {
                return BootpayApi::lookupResellerBilling(array('s_at' => '2026-11-01', 'e_at' => null));
            }, 'GET', '/v2/reseller/billing?s_at=2026-11-01', null),
            'listSellerAppKeyChains' => array(function () {
                return BootpayApi::listSellerAppKeyChains('a1');
            }, 'GET', '/v2/reseller/seller/app/key-chain/a1', null),
            'createSellerAppKeyChain' => array(function () {
                return BootpayApi::createSellerAppKeyChain(array('app_id' => 'a1', 'target' => 'pg', 'name' => 'k', 'is_supervisor' => false));
            }, 'POST', '/v2/reseller/seller/app/key-chain', array('app_id' => 'a1', 'target' => 'pg', 'name' => 'k', 'is_supervisor' => false)),
            'revokeSellerAppKeyChain' => array(function () {
                return BootpayApi::revokeSellerAppKeyChain('k1', 'a1', 'commerce');
            }, 'DELETE', '/v2/reseller/seller/app/key-chain/k1?app_id=a1&target=commerce', null),
            'listKeyChainScopes' => array(function () {
                return BootpayApi::listKeyChainScopes('pg');
            }, 'GET', '/v2/reseller/scopes?target=pg', null),
            'reissueSellerAppKeys' => array(function () {
                return BootpayApi::reissueSellerAppKeys('a1', 'commerce');
            }, 'POST', '/v2/reseller/seller/app/keys/reissue', array('app_id' => 'a1', 'target' => 'commerce')),
            'updateSellerPaymentResources' => array(function () {
                return BootpayApi::updateSellerPaymentResources('a1', array(array('pg' => 'nicepay', 'method' => 'card', 'status' => 'off')));
            }, 'PATCH', '/v2/reseller/seller/app/resource/a1', array('resources' => array(array('pg' => 'nicepay', 'method' => 'card', 'status' => 'off')))),
            'memberInvite' => array(function () {
                return BootpayApi::memberInvite(array('app_id' => 'a1', 'email' => 'm@b.com', 'provider_level' => 'none'));
            }, 'POST', '/v2/reseller/invite', array('app_id' => 'a1', 'email' => 'm@b.com', 'provider_level' => 'none')),
            'createOnboardingSession' => array(function () {
                return BootpayApi::createOnboardingSession('p1', array('kind' => 'pg_join', 'allowed_pgs' => array('nicepay')));
            }, 'POST', '/v2/reseller/seller/p1/onboarding/session', array('kind' => 'pg_join', 'allowed_pgs' => array('nicepay'))),
            'listSellerOnboardings' => array(function () {
                return BootpayApi::listSellerOnboardings('p1', 'o1');
            }, 'GET', '/v2/reseller/seller/p1/onboarding?onboarding_id=o1', null),
            'submitSellerOnboarding' => array(function () {
                return BootpayApi::submitSellerOnboarding('p1', array('pg_alias' => 'nicepay', 'agreements' => array(), 'seller_type' => 3, 'real_type' => 0), 'idem-1');
            }, 'POST', '/v2/reseller/seller/p1/onboarding', array('pg_alias' => 'nicepay', 'agreements' => array(), 'seller_type' => 3, 'real_type' => 0), array('Idempotency-Key' => 'idem-1')),
            'updateSellerOnboarding' => array(function () {
                return BootpayApi::updateSellerOnboarding('p1', 'o1', array('agreements' => array(), 'remove_business_license' => true));
            }, 'PUT', '/v2/reseller/seller/p1/onboarding/o1', array('agreements' => array(), 'remove_business_license' => true)),
            'createSellerFileGrant' => array(function () {
                return BootpayApi::createSellerFileGrant('p1', array('kind' => 'business_license'));
            }, 'POST', '/v2/reseller/seller/p1/files/grant', array('kind' => 'business_license')),
            'listAgreements' => array(function () {
                return BootpayApi::listAgreements(array('pg_terms', 'privacy_third_party'));
            }, 'GET', '/v2/reseller/agreements?codes=pg_terms%2Cprivacy_third_party', null),
            'listOnboardingDocuments' => array(function () {
                return BootpayApi::listOnboardingDocuments('p1', 'o1');
            }, 'GET', '/v2/reseller/seller/p1/onboarding/o1/documents', null),
            'downloadOnboardingDocument' => array(function () {
                return BootpayApi::downloadOnboardingDocument('p1', 'o1', 'business_license');
            }, 'GET', '/v2/reseller/seller/p1/onboarding/o1/documents/business_license', null),
            'lookupResellerWebhook' => array(function () {
                return BootpayApi::lookupResellerWebhook();
            }, 'GET', '/v2/reseller/webhook', null),
            'updateResellerWebhook' => array(function () {
                return BootpayApi::updateResellerWebhook(array('url' => 'https://x.com/r', 'events' => array(), 'rotate_secret' => true));
            }, 'PUT', '/v2/reseller/webhook', array('url' => 'https://x.com/r', 'events' => array(), 'rotate_secret' => true)),
            'linkAlimtalkChannel' => array(function () {
                return BootpayApi::linkAlimtalkChannel('ksp1', array('a1', 'a2'));
            }, 'POST', '/v2/reseller/alimtalk/channel/link', array('ksp_id' => 'ksp1', 'app_ids' => array('a1', 'a2'))),
            'testDestroyProvider' => array(function () {
                return BootpayApi::testDestroyProvider('p1');
            }, 'DELETE', '/v2/reseller/test/seller/p1', null),
        );
    }

    public function testAllResellerMethodsAreCovered()
    {
        $this->assertCount(34, self::resellerCases());
        foreach (array_keys(self::resellerCases()) as $name) {
            $this->assertTrue(method_exists(BootpayApi::class, $name), $name);
        }
    }

    /**
     * @dataProvider resellerCases
     */
    public function testResellerWire($call, $method, $uri, $body, $headers = array())
    {
        $call();
        $req = self::lastRequest();
        $this->assertNotNull($req, '요청이 echo 서버에 닿지 않았다');
        $this->assertEquals($method, $req->method);
        $this->assertEquals($uri, $req->uri);
        $this->assertEquals('Basic ' . base64_encode('ck:sk'), self::echoHeader($req, 'Authorization'));
        if ($body === null) {
            $this->assertSame('', $req->raw_body);
        } else {
            $this->assertSame($body, json_decode($req->raw_body, true));
        }
        foreach ((array)$headers as $name => $value) {
            $this->assertEquals($value, self::echoHeader($req, $name));
        }
        if (empty($headers)) {
            $this->assertNull(self::echoHeader($req, 'Idempotency-Key'));
        }
    }

    public function testJsonResponseIsDecoded()
    {
        $res = BootpayApi::lookupSeller('p1');
        $this->assertTrue($res->echo);
        $this->assertEquals('/v2/reseller/seller/p1', $res->uri);
    }

    public function testEmptyBody200IsSuccess()
    {
        $res = BootpayApi::testDestroyProvider('p1');
        $this->assertInstanceOf(\stdClass::class, $res);
        $this->assertFalse(isset($res->error_code));
    }

    public function testDownloadReturnsBytes()
    {
        $file = BootpayApi::downloadOnboardingDocument('p1', 'o1', 'business_license');
        $this->assertSame("%PDF-1.4\x00\xff", $file->data);
        $this->assertFalse(isset($file->body));
        $this->assertEquals('application/pdf', $file->content_type);
        $this->assertEquals('사업자.pdf', $file->filename);
        $this->assertEquals('*/*', self::echoHeader(self::lastRequest(), 'Accept'));

        $error = BootpayApi::downloadOnboardingDocument('p1', 'o1', 'missing');
        $this->assertEquals('PW_BUSINESS_LICENSE_NOT_FOUND', $error->error_code);
    }

    public function testDownloadJsonWith2xxIsError()
    {
        $res = BootpayApi::downloadOnboardingDocument('p1', 'o1', 'json_ok');
        $this->assertEquals('NOT_A_FILE', $res->error_code);
        $this->assertFalse(isset($res->data));
    }

    public function testDownloadErrorWithoutErrorCodeGetsFallbackCode()
    {
        $res = BootpayApi::downloadOnboardingDocument('p1', 'o1', 'json_no_code');
        $this->assertSame(-100, $res->error_code);
        $this->assertEquals('준비 중', $res->message);
        $this->assertFalse(isset($res->data));

        $res = BootpayApi::downloadOnboardingDocument('p1', 'o1', 'bad_gateway');
        $this->assertSame(-100, $res->error_code);
        $this->assertEquals('Bad Gateway', $res->message);
    }

    public function testBodylessWriteSendsContentLengthZero()
    {
        BootpayApi::retrySellerAppCommerce('a1');
        $req = self::lastRequest();
        $this->assertEquals('PUT', $req->method);
        $this->assertSame('', $req->raw_body);
        $this->assertSame('0', self::echoHeader($req, 'Content-Length'));

        BootpayApi::lookupSeller('p1');
        $this->assertNull(self::echoHeader(self::lastRequest(), 'Content-Length'));
        BootpayApi::testDestroyProvider('p1');
        $this->assertNull(self::echoHeader(self::lastRequest(), 'Content-Length'));
    }

    public function testIdempotencyKeyWithLineBreakThrowsWithoutRequest()
    {
        foreach (array("k1\r\nX-Injected: 1", "k1\nX-Injected: 1", "k1\r") as $key) {
            try {
                BootpayApi::submitSellerOnboarding('p1', array('pg_alias' => 'nicepay'), $key);
                $this->fail('줄바꿈이 든 Idempotency-Key 인데 예외가 없다');
            } catch (\InvalidArgumentException $e) {
                $this->assertFileDoesNotExist(self::recordFile());
            }
        }
    }

    public function testNonUtf8BodyThrowsWithoutRequest()
    {
        try {
            BootpayApi::createSeller(array('primary_key' => "pk\xff"));
            $this->fail('JSON 으로 못 만드는 본문인데 예외가 없다');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('UTF-8', $e->getMessage());
            $this->assertFileDoesNotExist(self::recordFile());
        }
    }

    public function testQueryDropsNullEmptyStringAndEmptyArray()
    {
        BootpayApi::lookupResellerBilling(array('s_at' => '', 'e_at' => null, 'page' => 1, 'limit' => array()));
        $this->assertEquals('/v2/reseller/billing?page=1', self::lastRequest()->uri);

        BootpayApi::listSellerOnboardings('p1', '');
        $this->assertEquals('/v2/reseller/seller/p1/onboarding', self::lastRequest()->uri);

        BootpayApi::listAgreements(array());
        $this->assertEquals('/v2/reseller/agreements', self::lastRequest()->uri);

        BootpayApi::listAgreements(array('', 'pg_terms'));
        $this->assertEquals('/v2/reseller/agreements?codes=pg_terms', self::lastRequest()->uri);

        BootpayApi::listPgs('');
        $this->assertEquals('/v2/reseller/pgs', self::lastRequest()->uri);
    }

    public static function requiredValueCases()
    {
        return array(
            'listSellerApps.provider_id' => array(function () {
                BootpayApi::listSellerApps(array('page' => 1));
            }),
            'revokeSellerAppKeyChain.app_id' => array(function () {
                BootpayApi::revokeSellerAppKeyChain('k1', '', 'pg');
            }),
            'revokeSellerAppKeyChain.target' => array(function () {
                BootpayApi::revokeSellerAppKeyChain('k1', 'a1', null);
            }),
            'listKeyChainScopes.target' => array(function () {
                BootpayApi::listKeyChainScopes('');
            }),
            'reissueSellerAppKeys.app_id' => array(function () {
                BootpayApi::reissueSellerAppKeys(null, 'pg');
            }),
            'reissueSellerAppKeys.target' => array(function () {
                BootpayApi::reissueSellerAppKeys('a1', ' ');
            }),
            'updateCommerceWebhook.url missing' => array(function () {
                BootpayApi::updateCommerceWebhook('a1', array('events' => array()));
            }),
            'updateCommerceWebhook.url null' => array(function () {
                BootpayApi::updateCommerceWebhook('a1', array('url' => null));
            }),
            'updateResellerWebhook.url missing' => array(function () {
                BootpayApi::updateResellerWebhook(array('events' => array()));
            }),
            'updateResellerWebhook.url null' => array(function () {
                BootpayApi::updateResellerWebhook(array('url' => null));
            }),
            'downloadOnboardingDocument.kind' => array(function () {
                BootpayApi::downloadOnboardingDocument('p1', 'o1', '');
            }),
        );
    }

    /**
     * @dataProvider requiredValueCases
     */
    public function testRequiredValuesThrowWithoutRequest($call)
    {
        try {
            $call();
            $this->fail('필수값이 빠졌는데 예외가 없다');
        } catch (\InvalidArgumentException $e) {
            $this->assertFileDoesNotExist(self::recordFile());
        }
    }

    public function testEmptyObjectFieldsAreSentAsJsonObjects()
    {
        BootpayApi::createSeller(array('primary_key' => 'pk', 'project' => array(), 'resources' => array(array('pg' => 'nicepay', 'method' => 'card', 'resource' => array()))));
        $this->assertSame('{"primary_key":"pk","project":{},"resources":[{"pg":"nicepay","method":"card","resource":{}}]}', self::lastRequest()->raw_body);

        BootpayApi::createSellerApp(array());
        $this->assertSame('{}', self::lastRequest()->raw_body);

        BootpayApi::updateSellerPaymentResources('a1', array(array('pg' => 'nicepay', 'method' => 'card', 'resource' => array())));
        $this->assertSame('{"resources":[{"pg":"nicepay","method":"card","resource":{}}]}', self::lastRequest()->raw_body);

        BootpayApi::createOnboardingSession('p1', array('kind' => 'pg_join', 'prefill' => array(), 'brand' => array(), 'locked' => array()));
        $this->assertSame('{"kind":"pg_join","prefill":{},"brand":{},"locked":[]}', self::lastRequest()->raw_body);

        BootpayApi::submitSellerOnboarding('p1', array('business_license' => array(), 'agreements' => array(array('code' => 'pg_terms', 'signer' => array()))));
        $this->assertSame('{"business_license":{},"agreements":[{"code":"pg_terms","signer":{}}]}', self::lastRequest()->raw_body);

        BootpayApi::updateSellerOnboarding('p1', 'o1', array('business_license' => array()));
        $this->assertSame('{"business_license":{}}', self::lastRequest()->raw_body);

        BootpayApi::updateResellerWebhook(array('url' => ''));
        $this->assertSame('{"url":""}', self::lastRequest()->raw_body);
    }

    public function testBlankPathIdThrows()
    {
        $this->expectException(\InvalidArgumentException::class);
        BootpayApi::lookupSeller('');
    }

    public function testWebhookUpdateRequiresUrlKey()
    {
        $this->expectException(\InvalidArgumentException::class);
        BootpayApi::updateResellerWebhook(array('events' => array()));
    }
}
