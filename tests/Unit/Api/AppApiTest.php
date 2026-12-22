<?php declare(strict_types=1);

namespace RH\Tweakwise\Tests\Unit\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RH\Tweakwise\Api\AppApi;
use RH\Tweakwise\Core\Content\Frontend\FrontendEntity;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection as CalculatedPriceCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerEntity;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\ProductStream\ProductStreamCollection;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlCollection;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Symfony\Component\Routing\RouterInterface;

class AppApiTest extends TestCase
{
    private RouterInterface $router;

    protected function setUp(): void
    {
        $this->router = $this->createMock(RouterInterface::class);
        $this->router->method('generate')->willReturn('/product/test');
    }

    private function createFrontend(): FrontendEntity
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId('test-domain-id');
        $domain->setUrl('https://example.com');

        $frontend = new FrontendEntity();
        $frontend->setSalesChannelDomains(new SalesChannelDomainCollection([$domain]));
        $frontend->setBackendSyncProperties([
            'main' => [
                'name' => true,
                'unitPrice' => true,
                'availableStock' => true,
                'manufacturer' => true,
                'url' => true,
                'images' => true,
                'categories' => true,
                'groupcode' => true,
            ],
            'properties' => [],
            'customFields' => [],
        ]);

        return $frontend;
    }

    private function createBaseProduct(): SalesChannelProductEntity
    {
        $manufacturer = new ProductManufacturerEntity();
        $manufacturer->setId(Uuid::randomHex());
        $manufacturer->setTranslated(['name' => 'Test Brand']);

        $seoUrl = new SeoUrlEntity();
        $seoUrl->setId(Uuid::randomHex());
        $seoUrl->setIsCanonical(true);
        $seoUrl->setSeoPathInfo('product/test-product');

        $product = new SalesChannelProductEntity();
        $product->setId(Uuid::randomHex());
        $product->setProductNumber('TEST-001');
        $product->setTranslated(['name' => 'Test Product']);
        $product->setAvailableStock(10);
        $product->setManufacturer($manufacturer);
        $product->setSeoUrls(new SeoUrlCollection([$seoUrl]));
        $product->setCalculatedPrice(new CalculatedPrice(29.99, 29.99, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $product->assign([
            'calculatedPrices' => new CalculatedPriceCollection(),
            'categories' => new CategoryCollection(),
            'streams' => new ProductStreamCollection(),
        ]);

        return $product;
    }

    /**
     * Creates a Guzzle client with a MockHandler that returns a 200 for the POST call
     * and captures all requests into $history.
     *
     * getProductData() and getCategoryData() are mocked on AppApi directly,
     * so only the final POST/PATCH hits the Guzzle client.
     */
    private function createCapturingClient(array &$history): Client
    {
        $mock = new MockHandler([new Response(200, [], '{}')]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        return new Client(['handler' => $stack]);
    }

    private function createApi(Client $client): AppApi
    {
        $api = $this->getMockBuilder(AppApi::class)
            ->setConstructorArgs(['instance-key', 'access-token', $this->router, $client])
            ->onlyMethods(['getProductData', 'getCategoryData'])
            ->getMock();

        // Simulate product not yet in Tweakwise → triggers POST path
        $api->method('getProductData')->willReturn(['error' => true, 'code' => 404, 'message' => 'Not Found']);
        $api->method('getCategoryData')->willReturn([]);

        return $api;
    }

    private function getPostedData(array $history): array
    {
        return json_decode((string) $history[0]['request']->getBody(), true);
    }

    public function testNameUsesProductTranslation(): void
    {
        $history = [];
        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($this->createBaseProduct(), $this->createFrontend(), null, []);

        $this->assertEquals('Test Product', $this->getPostedData($history)['Name']);
    }

    public function testCreateUsesAppApiContractAndAuthentication(): void
    {
        $history = [];
        $product = $this->createBaseProduct();
        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), null, []);

        $request = $history[0]['request'];
        $data = $this->getPostedData($history);
        $this->assertSame('https://app-api.tweakwise.com/item', (string) $request->getUri());
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('instance-key', $request->getHeaderLine('TWN-InstanceKey'));
        $this->assertSame('access-token', $request->getHeaderLine('TWN-Authentication'));
        $this->assertNotEmpty($data['ArticleNumber']);
        $this->assertArrayNotHasKey('Type', $data);
        $this->assertSame(['Key' => 'item_type', 'Values' => ['product']], $data['Attributes'][0]);
    }

    public function testExistingItemIsPatchedWithAppApiPayload(): void
    {
        $history = [];
        $api = $this->getMockBuilder(AppApi::class)
            ->setConstructorArgs(['instance-key', 'access-token', $this->router, $this->createCapturingClient($history)])
            ->onlyMethods(['getProductData', 'getCategoryData'])
            ->getMock();
        $api->method('getProductData')->willReturn(['ArticleNumber' => 'existing']);

        $api->syncProductData($this->createBaseProduct(), $this->createFrontend(), null, []);

        $request = $history[0]['request'];
        $data = $this->getPostedData($history);
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertSame('app-api.tweakwise.com', $request->getUri()->getHost());
        $this->assertStringStartsWith('/item/', $request->getUri()->getPath());
        $this->assertArrayNotHasKey('ArticleNumber', $data);
        $this->assertArrayNotHasKey('Type', $data);
    }

    public function testFailedItemLookupDoesNotWriteToAppApi(): void
    {
        $history = [];
        $api = $this->getMockBuilder(AppApi::class)
            ->setConstructorArgs(['instance-key', 'access-token', $this->router, $this->createCapturingClient($history)])
            ->onlyMethods(['getProductData'])
            ->getMock();
        $error = ['error' => true, 'code' => 429, 'message' => 'Rate limited'];
        $api->method('getProductData')->willReturn($error);

        $this->assertSame($error, $api->syncProductData($this->createBaseProduct(), $this->createFrontend(), null, []));
        $this->assertSame([], $history);
    }

    public function testFailedCategoryLookupDoesNotWriteToAppApi(): void
    {
        $history = [];
        $api = $this->getMockBuilder(AppApi::class)
            ->setConstructorArgs(['instance-key', 'access-token', $this->router, $this->createCapturingClient($history)])
            ->onlyMethods(['getProductData', 'getCategoryData'])
            ->getMock();
        $api->method('getProductData')->willReturn(['ArticleNumber' => 'existing']);
        $error = ['error' => true, 'code' => 503, 'message' => 'Unavailable'];
        $api->method('getCategoryData')->willReturn($error);
        $product = $this->createBaseProduct();
        $category = new CategoryEntity();
        $category->setId(Uuid::randomHex());
        $product->setCategories(new CategoryCollection([$category]));

        $this->assertSame($error, $api->syncProductData($product, $this->createFrontend(), null, []));
        $this->assertSame([], $history);
    }

    public function testItemAndCategoryLookupsUseAppApi(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{"ArticleNumber":"item"}'),
            new Response(200, [], '{"CategoryId":42}'),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $api = new AppApi('instance-key', 'access-token', $this->router, new Client(['handler' => $stack]));
        $category = new CategoryEntity();
        $category->setId('category-id');

        $this->assertSame(['ArticleNumber' => 'item'], $api->getProductData($this->createBaseProduct(), 'domain-id'));
        $this->assertSame(['CategoryId' => 42], $api->getCategoryData($category, 'domain-id'));
        $this->assertSame('app-api.tweakwise.com', $history[0]['request']->getUri()->getHost());
        $this->assertStringStartsWith('/item/', $history[0]['request']->getUri()->getPath());
        $this->assertSame('/category/getbykey/' . md5('category-id_domain-id'), $history[1]['request']->getUri()->getPath());
        $this->assertSame('access-token', $history[1]['request']->getHeaderLine('TWN-Authentication'));
    }

    public function testCustomFieldValuesAreSentAsStrings(): void
    {
        $history = [];
        $product = $this->createBaseProduct();
        $product->setCustomFields(['amount' => 12, 'choices' => ['red', 'blue']]);
        $frontend = $this->createFrontend();
        $properties = $frontend->getBackendSyncProperties();
        $properties['customFields'] = ['amount' => true, 'choices' => true];
        $frontend->setBackendSyncProperties($properties);

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $frontend, null, ['amount' => 'Amount', 'choices' => 'Choices']);

        $attributes = $this->getPostedData($history)['Attributes'];
        $this->assertContains(['Key' => 'Amount', 'Values' => ['12']], $attributes);
        $this->assertContains(['Key' => 'Choices', 'Values' => ['red, blue']], $attributes);
    }

    public function testCategoryLookupPaginatesAndUsesParentPaths(): void
    {
        $records = [];
        for ($i = 1; $i <= 100; ++$i) {
            $records[] = ['Id' => $i, 'Name' => 'Category ' . $i, 'Parents' => []];
        }
        $mock = new MockHandler([
            new Response(200, [], json_encode(['Total' => 102, 'Records' => $records])),
            new Response(200, [], json_encode(['Total' => 102, 'Records' => [
                ['Id' => 101, 'Name' => 'Child', 'Parents' => [['Id' => 1, 'Name' => 'Category 1']]],
                ['Id' => 102, 'Name' => 'Grandchild', 'Parents' => [['Id' => 1, 'Name' => 'Category 1'], ['Id' => 101, 'Name' => 'Child']]],
            ]])),
        ]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $api = new AppApi('instance-key', 'access-token', $this->router, new Client(['handler' => $stack]));

        $categories = $api->getCategoryTree(2);

        $this->assertCount(101, $categories);
        $this->assertSame('Category 1 > Child', $categories[101]);
        $this->assertArrayNotHasKey(102, $categories);
        $this->assertSame('/category/lookup', $history[0]['request']->getUri()->getPath());
        $this->assertSame('limit=100&offset=100', $history[1]['request']->getUri()->getQuery());
        $this->assertSame('instance-key', $history[0]['request']->getHeaderLine('TWN-InstanceKey'));
        $this->assertSame('access-token', $history[0]['request']->getHeaderLine('TWN-Authentication'));
    }

    public function testCategoryLookupReportsInvalidResponse(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], '{}')]))]);
        $api = new AppApi('instance-key', 'access-token', $this->router, $client);

        $this->assertTrue($api->getCategoryTree()['error']);
    }

    /**
     * When a variant has no translated name the sync must fall back to the parent's
     * translated name. This mirrors the real production behaviour: Shopware's DAL
     * resolves translation inheritance so the feed template always receives the
     * parent name via product.translated.name. The sync must apply the same fallback
     * explicitly because the entity may arrive without DAL inheritance resolved.
     */
    public function testNameFallsBackToParentWhenVariantNameIsEmpty(): void
    {
        $history = [];
        $product = $this->createBaseProduct();
        $product->setTranslated([]);

        $parent = $this->createBaseProduct();
        $parent->setTranslated(['name' => 'Parent Product']);

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), $parent, []);

        $this->assertSame(
            'Parent Product',
            $this->getPostedData($history)['Name'],
            'Sync must fall back to parent name when variant translated.name is empty.'
        );
    }

    public function testPriceUsesCalculatedUnitPrice(): void
    {
        $history = [];
        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($this->createBaseProduct(), $this->createFrontend(), null, []);

        $this->assertEquals(29.99, $this->getPostedData($history)['Price']);
    }

    public function testStockUsesAvailableStock(): void
    {
        $history = [];
        $product = $this->createBaseProduct();
        $product->setAvailableStock(42);

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), null, []);

        $this->assertEquals(42, $this->getPostedData($history)['Stock']);
    }

    public function testBrandUsesManufacturerName(): void
    {
        $history = [];
        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($this->createBaseProduct(), $this->createFrontend(), null, []);

        $this->assertEquals('Test Brand', $this->getPostedData($history)['Brand']);
    }

    public function testUrlUsesCanonicalSeoUrl(): void
    {
        $history = [];
        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($this->createBaseProduct(), $this->createFrontend(), null, []);

        $this->assertEquals('https://example.com/product/test-product', $this->getPostedData($history)['Url']);
    }

    public function testImageUsesLargestThumbnail(): void
    {
        $history = [];

        $small = new MediaThumbnailEntity();
        $small->setId(Uuid::randomHex());
        $small->setWidth(200);
        $small->setUrl('https://example.com/small.jpg');

        $large = new MediaThumbnailEntity();
        $large->setId(Uuid::randomHex());
        $large->setWidth(800);
        $large->setUrl('https://example.com/large.jpg');

        $medium = new MediaThumbnailEntity();
        $medium->setId(Uuid::randomHex());
        $medium->setWidth(400);
        $medium->setUrl('https://example.com/medium.jpg');

        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setUrl('https://example.com/original.jpg');
        $media->setThumbnails(new MediaThumbnailCollection([$small, $large, $medium]));

        $cover = new ProductMediaEntity();
        $cover->setId(Uuid::randomHex());
        $cover->setMedia($media);

        $product = $this->createBaseProduct();
        $product->setCover($cover);

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), null, []);

        $this->assertEquals('https://example.com/large.jpg', $this->getPostedData($history)['Image']);
    }

    public function testImageFallsBackToOriginalUrlWhenNoThumbnails(): void
    {
        $history = [];

        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setUrl('https://example.com/original.jpg');
        $media->setThumbnails(new MediaThumbnailCollection());

        $cover = new ProductMediaEntity();
        $cover->setId(Uuid::randomHex());
        $cover->setMedia($media);

        $product = $this->createBaseProduct();
        $product->setCover($cover);

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), null, []);

        $this->assertEquals('https://example.com/original.jpg', $this->getPostedData($history)['Image']);
    }

    /**
     * When a product has multiple media items, the image must come from the
     * designated cover — not from the first media item in the collection.
     * A shop can have many product images but only one is set as the cover.
     */
    public function testImageUsesCoverEvenWhenNotFirstMediaItem(): void
    {
        $history = [];

        // First media item — NOT the cover
        $firstMedia = new MediaEntity();
        $firstMedia->setId(Uuid::randomHex());
        $firstMedia->setUrl('https://example.com/first-image.jpg');
        $firstMedia->setThumbnails(new MediaThumbnailCollection());
        $firstProductMedia = new ProductMediaEntity();
        $firstProductMedia->setId(Uuid::randomHex());
        $firstProductMedia->setMedia($firstMedia);
        $firstProductMedia->setPosition(1);

        // Second media item — this IS the cover
        $coverThumbnail = new MediaThumbnailEntity();
        $coverThumbnail->setId(Uuid::randomHex());
        $coverThumbnail->setWidth(600);
        $coverThumbnail->setUrl('https://example.com/cover-thumb.jpg');

        $coverMedia = new MediaEntity();
        $coverMedia->setId(Uuid::randomHex());
        $coverMedia->setUrl('https://example.com/cover-original.jpg');
        $coverMedia->setThumbnails(new MediaThumbnailCollection([$coverThumbnail]));
        $coverProductMedia = new ProductMediaEntity();
        $coverProductMedia->setId(Uuid::randomHex());
        $coverProductMedia->setMedia($coverMedia);
        $coverProductMedia->setPosition(2);

        $product = $this->createBaseProduct();
        $product->setCover($coverProductMedia);

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), null, []);

        $this->assertSame(
            'https://example.com/cover-thumb.jpg',
            $this->getPostedData($history)['Image'],
            'Image must be the cover thumbnail, not the first media item in the collection.'
        );
    }

    public function testGroupCodeUsesParentProductNumber(): void
    {
        $history = [];

        $product = $this->createBaseProduct();
        $product->setProductNumber('VARIANT-001');

        $parent = $this->createBaseProduct();
        $parent->setProductNumber('PARENT-001');

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), $parent, []);

        $this->assertEquals('PARENT-001', $this->getPostedData($history)['GroupCode']);
    }

    public function testGroupCodeUsesOwnProductNumberWhenNoParent(): void
    {
        $history = [];

        $product = $this->createBaseProduct();
        $product->setProductNumber('STANDALONE-001');

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), null, []);

        $this->assertEquals('STANDALONE-001', $this->getPostedData($history)['GroupCode']);
    }

    /**
     * When a parent product number is changed, the next sync must send the updated
     * groupcode. The groupcode is read from the entity at sync time — not cached —
     * so changing productNumber and triggering a sync always produces the correct value.
     *
     * This documents the fix for the report: "when I change the product number, the
     * url changes but the groupcode doesn't" — which was caused by groupcode not being
     * included in the sync payload at all before it was added.
     */
    public function testGroupCodeReflectsCurrentProductNumberAfterChange(): void
    {
        $history = [];

        $product = $this->createBaseProduct();
        $product->setProductNumber('VARIANT-001');

        $parent = $this->createBaseProduct();
        $parent->setProductNumber('PARENT-001');

        // First sync — original product number
        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), $parent, []);

        $this->assertSame('PARENT-001', $this->getPostedData($history)['GroupCode']);

        // Product number changes
        $parent->setProductNumber('PARENT-001-NEW');

        $history = [];
        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), $parent, []);

        $this->assertSame(
            'PARENT-001-NEW',
            $this->getPostedData($history)['GroupCode'],
            'GroupCode must reflect the current product number after it has been changed.'
        );
    }

    /**
     * The XML feed exports a 'visibility' attribute (1 / 3 / 4) so that Tweakwise can
     * differentiate link-only, search-only, and fully visible products.
     *
     * The backend sync has no corresponding 'visibility' field: it operates on individual
     * products triggered from the admin UI and does not replicate that attribute.
     *
     * This test documents and guards that design decision — if visibility is accidentally
     * added to the sync payload this test will fail and force a deliberate review.
     */
    public function testSyncDoesNotSendVisibilityField(): void
    {
        $history = [];
        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($this->createBaseProduct(), $this->createFrontend(), null, []);

        $posted = $this->getPostedData($history);
        $this->assertArrayNotHasKey(
            'visibility',
            $posted,
            'The backend sync must not send a "visibility" field. ' .
            'Visibility is intentionally only exported via the XML feed.'
        );
    }

    /**
     * A variant that is out of stock (availableStock = 0) must report Stock = 0, not the
     * parent\'s stock. This guards against the ?: vs ?? footgun where 0 is falsy in PHP.
     */
    public function testStockZeroVariantDoesNotFallBackToParentStock(): void
    {
        $history = [];

        $product = $this->createBaseProduct();
        $product->setAvailableStock(0);

        $parent = $this->createBaseProduct();
        $parent->setAvailableStock(99);

        $this->createApi($this->createCapturingClient($history))
            ->syncProductData($product, $this->createFrontend(), $parent, []);

        $this->assertSame(0, $this->getPostedData($history)['Stock']);
    }
}
