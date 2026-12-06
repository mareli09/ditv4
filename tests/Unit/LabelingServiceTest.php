<?php

namespace Tests\Unit;

use App\Services\LabelingService;
use App\Services\MlExportService;
use Tests\TestCase;

class LabelingServiceTest extends TestCase
{
    public function test_rubric_thresholds(): void
    {
        $this->assertSame('HIGH', LabelingService::classForScore(16));
        $this->assertSame('HIGH', LabelingService::classForScore(13));
        $this->assertSame('MODERATE', LabelingService::classForScore(12));
        $this->assertSame('MODERATE', LabelingService::classForScore(9));
        $this->assertSame('LOW', LabelingService::classForScore(8));
        $this->assertSame('LOW', LabelingService::classForScore(4));
    }

    public function test_cohen_kappa(): void
    {
        $this->assertNull(LabelingService::cohenKappa([]));
        $this->assertSame(1.0, LabelingService::cohenKappa([['HIGH', 'HIGH'], ['LOW', 'LOW'], ['MODERATE', 'MODERATE']]));
        // po = 0.5, pe = 0.5 -> 0
        $this->assertEqualsWithDelta(0.0, LabelingService::cohenKappa([['HIGH', 'HIGH'], ['HIGH', 'LOW'], ['LOW', 'HIGH'], ['LOW', 'LOW']]), 1e-9);
        // textbook example: po = 0.7, pe = 0.5 -> 0.4
        $pairs = array_merge(array_fill(0, 20, ['HIGH', 'HIGH']), array_fill(0, 5, ['HIGH', 'LOW']),
            array_fill(0, 10, ['LOW', 'HIGH']), array_fill(0, 15, ['LOW', 'LOW']));
        $this->assertEqualsWithDelta(0.4, LabelingService::cohenKappa($pairs), 1e-4);
    }

    public function test_kappa_bands(): void
    {
        $this->assertSame('substantial', LabelingService::kappaBand(0.69));
        $this->assertSame('almost perfect', LabelingService::kappaBand(0.85));
        $this->assertSame('moderate', LabelingService::kappaBand(0.5));
    }

    public function test_pii_is_stripped(): void
    {
        $this->assertSame('Email and call . See',
            MlExportService::stripPii('Email a.b@mail.com and call +63 917 123 4567. See https://x.y @juan'));
    }
}
