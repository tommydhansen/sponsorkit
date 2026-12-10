<?php

declare(strict_types=1);

namespace Sponsorkit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sponsorkit\Contribution;
use Sponsorkit\ContributionResult;
use Sponsorkit\Pkce;
use Sponsorkit\SponsorkitError;
use Sponsorkit\Target;

/** The conformance kit's test vectors and fixtures (sdks/conformance/fixtures). */
final class VectorsTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../../conformance/fixtures';

    /** @return array<string, mixed> */
    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(self::FIXTURES . "/{$name}"), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testTargetSetsHashAndParam(): void
    {
        foreach (self::fixture('vectors.json')['targetSets'] as $v) {
            $targets = Target::fromOptions($v['input']['github'] ?? null, $v['input']['openCollective'] ?? null);
            self::assertSame($v['param'], Target::param($targets));
            self::assertSame($v['targetsHash'], Target::hash($targets));
            self::assertSame($v['param'], Target::param(Target::coerce($v['input'])));
            self::assertSame($v['param'], Target::param(Target::coerce($v['param'])));
        }
    }

    public function testInvalidTargetsAreRejected(): void
    {
        foreach (self::fixture('vectors.json')['invalidTargets'] as $v) {
            try {
                Target::of($v['provider'], $v['account']);
                self::fail("accepted {$v['provider']}:{$v['account']}");
            } catch (SponsorkitError $e) {
                self::assertSame(SponsorkitError::INVALID_CONFIG, $e->errorCode());
            }
        }
    }

    public function testPkceVectors(): void
    {
        foreach (self::fixture('vectors.json')['pkce'] as $v) {
            self::assertSame($v['codeChallenge'], Pkce::codeChallenge($v['codeVerifier']));
        }
        $verifier = Pkce::generateCodeVerifier();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $verifier);
        self::assertNotSame($verifier, Pkce::generateCodeVerifier());
    }

    public function testContributionResultFixturesRoundTrip(): void
    {
        foreach (['contribution-result.json', 'contribution-result.partial.json', 'contribution-result.signed-out.json', 'contribution-result.disabled.json'] as $name) {
            $data = self::fixture($name);
            $data = $data['result'] ?? $data;
            unset($data['$comment']);
            $parsed = ContributionResult::fromArray($data);
            self::assertEquals($data, $parsed->toArray(), $name);
            self::assertEquals($parsed, ContributionResult::fromArray(json_decode((string) json_encode($parsed), true)));
        }
    }

    public function testNamedContributionsParse(): void
    {
        $file = self::fixture('contributions.json');
        $named = $file['contributions'] ?? $file;
        $count = 0;
        foreach ($named as $key => $c) {
            if (!is_array($c) || !isset($c['id'])) {
                continue;
            }
            $parsed = Contribution::fromArray($c);
            self::assertSame($c['id'], $parsed->id, (string) $key);
            $count++;
        }
        self::assertGreaterThan(0, $count);
    }

    public function testEmbeddedMockPresetsAreIdenticalToTheKit(): void
    {
        self::assertFileEquals(self::FIXTURES . '/mock-presets.json', __DIR__ . '/../../src/mock-presets.json');
    }

    public function testUnknownStatusMapsToPending(): void
    {
        $c = self::fixture('contribution-result.json')['contributions'][0];
        $c['status'] = 'something-new';
        self::assertSame('pending', Contribution::fromArray($c)->status);
    }
}
