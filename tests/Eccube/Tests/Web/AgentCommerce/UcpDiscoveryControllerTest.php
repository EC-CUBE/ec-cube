<?php

declare(strict_types=1);

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Eccube\Tests\Web\AgentCommerce;

use Eccube\Repository\BaseInfoRepository;
use Eccube\Service\AgentCommerce\Discovery\UcpProfileBuilder;
use Eccube\Tests\Service\AgentCommerce\Schema\SchemaValidatorTrait;
use Eccube\Tests\Web\AbstractWebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Layer 3': UCP discovery profile (/.well-known/ucp) の Web テスト.
 *
 * 一次仕様 (v2026-04-08, schemas/profile.json) の規範要件を検証する:
 *   - ラッパー = { "ucp": {...} (必須), "signing_keys": [JWK] (任意) }.
 *   - ucp.version は "YYYY-MM-DD" (= 2026-04-08), services / payment_handlers は object 必須.
 *   - services / capabilities / payment_handlers は reverse-domain 名をキーとし、エントリの配列を値とするレジストリ (ucp.json の $defs.base).
 *   - services は dev.ucp.shopping の REST バインディング 1 本. endpoint を基底に /catalog/search と
 *     /checkout-sessions が相対解決できる (catalog/rest.md L34 / checkout-rest.md L24「Base URL」).
 *   - discovery は常時公開 (フラグ無効化なし)・catalog capability / service を常時宣言する.
 *   - checkout capability (dev.ucp.shopping.checkout) は ucp_checkout_enabled のときだけ宣言する
 *     (UcpCheckoutController の 404 ゲートと一致).
 *   - signing_keys[] は EC 公開鍵 JWK のみ (秘密鍵パラメータ d/p/q/dp/dq/qi/oth/k 非混入).
 *   - 配信: Cache-Control public, max-age >= 60 (no-store/no-cache/private 禁止), HTTPS 想定・3xx 禁止.
 *   - 配信文書の ucp メンバは公式 schema ucp.json#/$defs/business_schema に適合する
 *     (schema 未取得環境では当該テストのみ skip. 取得手順は tests/Eccube/Tests/Service/AgentCommerce/README.md).
 *
 * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/v2026-04-08/source/schemas/ucp.json#L174
 * @see https://github.com/Universal-Commerce-Protocol/ucp/blob/main/source/schemas/profile.json
 */
final class UcpDiscoveryControllerTest extends AbstractWebTestCase
{
    use SchemaValidatorTrait;

    /**
     * 配信文書の ucp メンバを検証する公式 schema 定義 (v2026-04-08).
     */
    private const BUSINESS_SCHEMA_REF = 'https://ucp.dev/schemas/ucp.json#/$defs/business_schema';

    /**
     * UCP バージョン (date-based, YYYY-MM-DD).
     */
    private const UCP_VERSION = '2026-04-08';

    /**
     * reverse-domain キーを表す正規表現 (profile.json の propertyNames pattern).
     */
    private const REVERSE_DOMAIN_PATTERN = '/^[a-z][a-z0-9]*(?:\.[a-z][a-z0-9_]*)+$/';

    /**
     * JWK で公開鍵に出現してはならない秘密鍵パラメータ.
     *
     * @var string[]
     */
    private const PRIVATE_JWK_PARAMS = ['d', 'p', 'q', 'dp', 'dq', 'qi', 'oth', 'k'];

    /**
     * @return array<string, mixed>
     */
    private function requestProfile(): array
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('agent_ucp_discovery'));
        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), 'discovery 正常系は HTTP 200');

        $decoded = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($decoded, 'discovery profile MUST be a JSON object');

        return $decoded;
    }

    public function testRejectsPost(): void
    {
        $this->client->request(Request::METHOD_POST, $this->generateUrl('agent_ucp_discovery'));

        $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode(), 'The discovery document is served via GET only; POST must not be allowed');
    }

    // --- ラッパー / version ------------------------------------------------

    public function testProfileHasUcpWrapper(): void
    {
        $profile = $this->requestProfile();

        $this->assertArrayHasKey('ucp', $profile, 'The profile MUST contain the required top-level "ucp" object');
        $this->assertIsArray($profile['ucp']);
    }

    public function testUcpVersionIsDateBased(): void
    {
        $profile = $this->requestProfile();

        $this->assertArrayHasKey('version', $profile['ucp'], 'ucp.version is REQUIRED');
        $this->assertSame(self::UCP_VERSION, $profile['ucp']['version'], 'ucp.version MUST be the protocol version v2026-04-08');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $profile['ucp']['version'], 'ucp.version MUST be a "YYYY-MM-DD" date string');
    }

    public function testServicesAndPaymentHandlersAreObjects(): void
    {
        // JSON_FORCE_OBJECT に頼らず {} を出力できているかを raw 文字列で確認する.
        $this->client->request(Request::METHOD_GET, $this->generateUrl('agent_ucp_discovery'));
        $raw = (string) $this->client->getResponse()->getContent();

        $profile = json_decode($raw, true);
        $this->assertArrayHasKey('services', $profile['ucp'], 'ucp.services is REQUIRED');
        $this->assertArrayHasKey('payment_handlers', $profile['ucp'], 'ucp.payment_handlers is REQUIRED');

        // 配列(空)であっても JSON 上は {} でなければならない (object 必須).
        $this->assertStringNotContainsString('"payment_handlers":[]', $raw, 'ucp.payment_handlers MUST serialize as a JSON object {} (not an array []) even when empty');
    }

    // --- Catalog capability / Shopping service 宣言 ---------------------------

    public function testCatalogCapabilityAndShoppingServiceAlwaysDeclared(): void
    {
        $profile = $this->requestProfile();

        $this->assertArrayHasKey('capabilities', $profile['ucp']);
        $this->assertArrayHasKey('dev.ucp.shopping.catalog.search', $profile['ucp']['capabilities'], 'When Catalog API is enabled the search capability MUST be declared');
        $this->assertArrayHasKey('dev.ucp.shopping.catalog.lookup', $profile['ucp']['capabilities'], 'When Catalog API is enabled the lookup capability MUST be declared');

        $this->assertArrayHasKey(UcpProfileBuilder::SHOPPING_SERVICE_KEY, $profile['ucp']['services'], 'The shopping REST service (dev.ucp.shopping) MUST be declared; catalog and checkout paths are relative to its endpoint');
        $service = $profile['ucp']['services'][UcpProfileBuilder::SHOPPING_SERVICE_KEY][0] ?? null;
        $this->assertIsArray($service, 'The shopping service registry value MUST hold at least one entry');
        $this->assertSame('rest', $service['transport'], 'A REST service MUST declare transport "rest"');
        $this->assertArrayHasKey('endpoint', $service, 'A non-embedded service MUST declare an endpoint');
        $this->assertMatchesRegularExpression('#^https?://#', (string) $service['endpoint'], 'The service endpoint MUST be an absolute URL (RequestContext-derived, not a hardcoded path)');
    }

    /**
     * platform は services["dev.ucp.shopping"][].endpoint を基底に、仕様が定める相対パス
     * (/catalog/search, /checkout-sessions) を連結して各操作へ到達する. 実際のルートと一致しなければならない.
     */
    public function testShoppingServiceEndpointResolvesCatalogAndCheckoutPaths(): void
    {
        $profile = $this->requestProfile();
        $endpoint = (string) ($profile['ucp']['services'][UcpProfileBuilder::SHOPPING_SERVICE_KEY][0]['endpoint'] ?? '');

        $this->assertStringEndsNotWith('/', $endpoint, 'The endpoint is a base URL joined with spec-relative paths; it MUST NOT carry a trailing slash');
        $this->assertSame($this->generateUrl('agent_ucp_catalog_search', [], UrlGeneratorInterface::ABSOLUTE_URL), $endpoint.'/catalog/search', 'endpoint + "/catalog/search" MUST resolve to the catalog search route (catalog/rest.md)');
        $this->assertSame($this->generateUrl('ucp_checkout_create', [], UrlGeneratorInterface::ABSOLUTE_URL), $endpoint.'/checkout-sessions', 'endpoint + "/checkout-sessions" MUST resolve to the checkout create route (checkout-rest.md "Base URL")');
    }

    // --- Checkout capability 宣言 (ucp_checkout_enabled ゲート) ----------------

    public function testCheckoutCapabilityIsNotAdvertisedWhenDisabled(): void
    {
        $this->setUcpCheckoutEnabled(false);
        $profile = $this->requestProfile();

        $this->assertArrayNotHasKey(UcpProfileBuilder::CHECKOUT_CAPABILITY, $profile['ucp']['capabilities'], 'While ucp_checkout_enabled=false the checkout endpoints answer 404, so the capability MUST NOT be advertised');
    }

    public function testCheckoutCapabilityIsAdvertisedWhenEnabled(): void
    {
        $this->setUcpCheckoutEnabled(true);
        $profile = $this->requestProfile();

        $this->assertArrayHasKey(UcpProfileBuilder::CHECKOUT_CAPABILITY, $profile['ucp']['capabilities'], 'When ucp_checkout_enabled=true the checkout capability MUST be advertised so platforms can negotiate it');
        $entries = $profile['ucp']['capabilities'][UcpProfileBuilder::CHECKOUT_CAPABILITY];
        $this->assertTrue(array_is_list($entries) && $entries !== [], 'The capability registry value MUST be a non-empty array of entries');
        $this->assertSame(self::UCP_VERSION, $entries[0]['version'] ?? null, 'A capability entry MUST carry the entity version (YYYY-MM-DD)');
        $this->assertSame('https://ucp.dev/'.UcpProfileBuilder::UCP_VERSION.'/schemas/shopping/checkout.json', $entries[0]['schema'] ?? null, 'ucp.dev serves schemas only under the versioned path');
        $this->assertSame('https://ucp.dev/'.UcpProfileBuilder::UCP_VERSION.'/specification/checkout', $entries[0]['spec'] ?? null);
    }

    private function setUcpCheckoutEnabled(bool $enabled): void
    {
        $baseInfo = self::getContainer()->get(BaseInfoRepository::class)->get();
        $baseInfo->setUcpCheckoutEnabled($enabled);
        $this->entityManager->flush();
    }

    // --- reverse-domain キー -----------------------------------------------

    public function testRegistryKeysAreReverseDomain(): void
    {
        $profile = $this->requestProfile();

        foreach (['services', 'capabilities', 'payment_handlers'] as $registry) {
            $entries = $profile['ucp'][$registry] ?? [];
            if (!is_array($entries)) {
                continue;
            }
            foreach (array_keys($entries) as $key) {
                $this->assertMatchesRegularExpression(self::REVERSE_DOMAIN_PATTERN, (string) $key, sprintf('Key "%s" in ucp.%s MUST be a reverse-domain identifier', $key, $registry));
            }
        }
    }

    // --- レジストリの値の形 ------------------------------------------------

    public function testRegistryValuesAreListsOfEntries(): void
    {
        // ucp.json の $defs.base は、services / capabilities / payment_handlers の値を
        // エントリの配列 (JSON array) と定めている. 単一オブジェクトはスキーマ違反になる.
        $profile = $this->requestProfile();

        foreach (['services', 'capabilities', 'payment_handlers'] as $registry) {
            $this->assertArrayHasKey($registry, $profile['ucp']);
            foreach ($profile['ucp'][$registry] as $key => $entries) {
                $this->assertIsArray($entries, sprintf('ucp.%s.%s MUST be an array of entries', $registry, $key));
                $this->assertTrue(array_is_list($entries), sprintf('ucp.%s.%s MUST be a JSON array of entries, not a single object', $registry, $key));
                foreach ($entries as $entry) {
                    $this->assertIsArray($entry, sprintf('Each entry of ucp.%s.%s MUST be an object', $registry, $key));
                }
            }
        }
    }

    // --- signing_keys ------------------------------------------------------

    public function testSigningKeysAreEcPublicJwks(): void
    {
        $profile = $this->requestProfile();

        $this->assertArrayHasKey('signing_keys', $profile, 'A merchant with a signing key MUST advertise it in signing_keys[] (key auto-generated on enable)');
        $this->assertNotEmpty($profile['signing_keys']);

        foreach ($profile['signing_keys'] as $jwk) {
            $this->assertSame('EC', $jwk['kty'] ?? null, 'UCP signing keys MUST be EC keys (kty:"EC")');
            $this->assertContains($jwk['crv'] ?? null, ['P-256', 'P-384'], 'UCP signing key curve MUST be P-256 or P-384');
            $this->assertArrayHasKey('kid', $jwk, 'A signing JWK MUST carry a kid');
            $this->assertArrayHasKey('x', $jwk, 'An EC public JWK MUST carry the x coordinate');
            $this->assertArrayHasKey('y', $jwk, 'An EC public JWK MUST carry the y coordinate');
            // ext-sodium が無い環境では phpseclib が padding 付きを返すため, 配信文書で正規化を保証する.
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', (string) $jwk['x'], 'RFC 7515 §2: JWK x MUST be base64url without trailing "=" padding');
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', (string) $jwk['y'], 'RFC 7515 §2: JWK y MUST be base64url without trailing "=" padding');
        }
    }

    public function testSigningKeysDoNotLeakPrivateParameters(): void
    {
        $profile = $this->requestProfile();

        $this->assertArrayHasKey('signing_keys', $profile);
        foreach ($profile['signing_keys'] as $jwk) {
            foreach (self::PRIVATE_JWK_PARAMS as $param) {
                $this->assertArrayNotHasKey($param, $jwk, sprintf('signing_keys[] is a public advertisement; the private JWK parameter "%s" MUST NOT appear', $param));
            }
        }
    }

    // --- 配信ヘッダ --------------------------------------------------------

    public function testCacheControlIsPublicWithMinimumMaxAge(): void
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('agent_ucp_discovery'));
        $response = $this->client->getResponse();

        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('public', $cacheControl, 'The discovery document MUST be served with Cache-Control: public');

        $this->assertMatchesRegularExpression('/max-age=(\d+)/', $cacheControl, 'The discovery document MUST declare a max-age');
        preg_match('/max-age=(\d+)/', $cacheControl, $m);
        $this->assertGreaterThanOrEqual(60, (int) $m[1], 'Cache-Control max-age MUST be >= 60 seconds');

        foreach (['no-store', 'no-cache', 'private'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $cacheControl, sprintf('The discovery document MUST NOT use Cache-Control "%s"', $forbidden));
        }
    }

    public function testServedAsJson(): void
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('agent_ucp_discovery'));
        $response = $this->client->getResponse();

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'), 'The discovery document MUST be served as application/json');
        $this->assertFalse($response->isRedirection(), 'The discovery document MUST be served directly (no 3xx redirect)');
    }

    // --- 公式 schema 契約 ----------------------------------------------------

    /**
     * 配信された生 JSON の ucp メンバを、UCP 公式 schema (v2026-04-08) で検証する.
     *
     * 散文の MUST に現れない構造制約 (レジストリの値がエントリの配列であること等) は schema でしか
     * 表現されないため、手書き断言とは別に schema そのもので機械検証する. 空レジストリの {} 正規化
     * (UcpDiscoveryController::normalizeForJson) を含めて検証するため、連想配列ではなく
     * レスポンス本文 (生 JSON) をそのまま渡す.
     */
    public function testProfileConformsToOfficialBusinessSchema(): void
    {
        $this->client->request(Request::METHOD_GET, $this->generateUrl('agent_ucp_discovery'));
        $raw = (string) $this->client->getResponse()->getContent();

        $document = json_decode($raw);
        $this->assertIsObject($document, 'The discovery document MUST be a JSON object');
        $this->assertObjectHasProperty('ucp', $document, 'The profile MUST contain the required top-level "ucp" object');

        $this->assertValidUcpJson(
            self::BUSINESS_SCHEMA_REF,
            (string) json_encode($document->ucp, JSON_UNESCAPED_SLASHES),
            'The served ucp member MUST satisfy ucp.json#/$defs/business_schema (v2026-04-08).'
        );
    }
}
