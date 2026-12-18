<?php

namespace Tests\Feature;

use App\Services\ChinaWayBillPackageImportService;
use App\Services\ChinaWayBillService;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class ChinaClassificationMappingTest extends TestCase
{
    private function mappedType(array $fields): ?string
    {
        $service = Mockery::mock(ChinaWayBillService::class);
        $service->shouldReceive('extractImages')
            ->zeroOrMoreTimes()
            ->andReturn([]);

        $this->app->instance(
            ChinaWayBillService::class,
            $service
        );

        $row = array_merge([
            'Number' => 'TEST-ONLY',
            'GoodsName' => 'TEST-ONLY',
            'ExpressQTY' => 1,
            'CustomerNumber' => 'TEST-ONLY',
            'CustomerName' => 'TEST-ONLY',
        ], $fields);

        $method = new ReflectionMethod(
            ChinaWayBillPackageImportService::class,
            'mapChinaPackage'
        );

        $data = $method->invoke(
            app(ChinaWayBillPackageImportService::class),
            $row,
            null
        );

        return $data['pricing_type'] ?? null;
    }

    public function test_sensitive_category_becomes_sc(): void
    {
        $this->assertSame(
            'SC',
            $this->mappedType(['category' => 'Sensitive'])
        );
    }

    public function test_blank_type_with_sensitive_becomes_sc(): void
    {
        $this->assertSame(
            'SC',
            $this->mappedType([
                'category' => 'Sensitive',
                'pricing_type' => '',
            ])
        );
    }

    public function test_explicit_gc_remains_gc(): void
    {
        $this->assertSame(
            'GC',
            $this->mappedType(['pricing_type' => 'GC'])
        );
    }

    public function test_explicit_sc_remains_sc(): void
    {
        $this->assertSame(
            'SC',
            $this->mappedType(['pricingType' => 'SC'])
        );
    }

    public function test_unknown_category_remains_unclassified(): void
    {
        $this->assertNull(
            $this->mappedType(['category' => 'Unknown'])
        );
    }

    public function test_conflicting_gc_and_sensitive_is_unclassified(): void
    {
        $this->assertNull(
            $this->mappedType([
                'category' => 'Sensitive',
                'pricing_type' => 'GC',
            ])
        );
    }
}
