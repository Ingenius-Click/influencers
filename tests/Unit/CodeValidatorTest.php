<?php

namespace Ingenius\Influencers\Tests\Unit;

use Illuminate\Support\Facades\DB;
use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Models\InfluencerCode;
use Ingenius\Influencers\Services\CodeValidator;
use Ingenius\Influencers\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** REQ-002 · RULE-001/002 · DEC-015 */
class CodeValidatorTest extends TestCase
{
    private function validate(string $code, ?int $ignoreId = null): array
    {
        return app(CodeValidator::class)->validate($code, $ignoreId);
    }

    public static function badFormats(): array
    {
        return [['ABC'], ['ABCDEFG'], ['AB-C1'], ['AB C1'], ['ÑAND1']];
    }

    #[DataProvider('badFormats')]
    public function test_rejects_bad_format(string $code): void
    {
        $this->assertNotEmpty($this->validate($code));
    }

    public function test_accepts_valid_code_case_insensitive(): void
    {
        $this->assertSame([], $this->validate('ANA1'));
        $this->assertSame([], $this->validate('ananav'));
    }

    public function test_code_is_stored_uppercase(): void
    {
        $code = $this->makeCode('anav1');
        $this->assertSame('ANAV1', $code->fresh()->code);
        $this->assertSame('ANAV1', DB::table('influencer_codes')->value('code'));
    }

    public function test_code_is_trimmed_and_uppercased(): void
    {
        $this->assertSame('ANA1', $this->makeCode(' ana1 ')->fresh()->code);
    }

    public function test_rejects_duplicate_and_ignores_itself(): void
    {
        $code = $this->makeCode('ANAV1');
        $this->assertNotEmpty($this->validate('anav1'));
        $this->assertSame([], $this->validate('ANAV1', $code->id));
    }

    public function test_collides_with_product_name(): void
    {
        $this->insertProduct('Gorra', 'SKU-1');
        $this->assertNotEmpty($this->validate('GORRA'));
    }

    public function test_collides_with_product_sku(): void
    {
        $this->insertProduct('Camiseta roja', 'cam01');
        $this->assertNotEmpty($this->validate('CAM01'));
    }

    public function test_collides_with_variant_sku(): void
    {
        $productId = $this->insertProduct('Camiseta roja', 'CAM-ROJA');
        DB::table('product_variants')->insert([
            'product_id' => $productId, 'sku' => 'camxl', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertNotEmpty($this->validate('CAMXL'));
    }

    public function test_collides_with_category_name(): void
    {
        DB::table('categories')->insert([
            'name' => 'Gafas', 'slug' => 'gafas', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertNotEmpty($this->validate('GAFAS'));
    }

    private function makeCode(string $code): InfluencerCode
    {
        $influencer = Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active']);

        return $influencer->codes()->create(['campaign_id' => $this->makeCampaign()->id, 'code' => $code]);
    }
}
