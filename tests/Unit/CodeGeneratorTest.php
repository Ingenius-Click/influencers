<?php

namespace Ingenius\Influencers\Tests\Unit;

use Ingenius\Influencers\Models\Influencer;
use Ingenius\Influencers\Services\CodeGenerator;
use Ingenius\Influencers\Services\CodeValidator;
use Ingenius\Influencers\Tests\TestCase;

/** REQ-002 · RULE-001/002 */
class CodeGeneratorTest extends TestCase
{
    public function test_base_is_alias3_plus_campaign3(): void
    {
        $this->assertSame('ANANAV', app(CodeGenerator::class)->suggest('ana', $this->makeCampaign(['name' => 'Navidad 2026'])));
    }

    public function test_falls_back_to_suffix_when_taken(): void
    {
        $campaign = $this->makeCampaign(['name' => 'Navidad']);
        Influencer::create(['name' => 'Ana', 'alias' => 'ana', 'status' => 'active'])
            ->codes()->create(['campaign_id' => $campaign->id, 'code' => 'ANANAV']);

        $code = app(CodeGenerator::class)->suggest('ana', $campaign);

        $this->assertSame('ANANA1', $code);
        $this->assertSame([], app(CodeValidator::class)->validate($code));
    }

    public function test_always_returns_valid_code_for_short_inputs(): void
    {
        $code = app(CodeGenerator::class)->suggest('@x', $this->makeCampaign(['name' => '!']));
        $this->assertSame([], app(CodeValidator::class)->validate($code));
    }

    public function test_throws_when_no_valid_code_can_be_found(): void
    {
        $this->app->instance(CodeValidator::class, new class extends CodeValidator {
            public function validate(string $code, ?int $ignoreId = null): array
            {
                return ['always invalid'];
            }
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not generate');

        app(CodeGenerator::class)->suggest('ana', $this->makeCampaign());
    }
}
