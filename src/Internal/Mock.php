<?php

declare(strict_types=1);

namespace Sponsorkit\Internal;

use Sponsorkit\Contribution;
use Sponsorkit\ContributionResult;
use Sponsorkit\SponsorkitError;
use Sponsorkit\Supporter;
use Sponsorkit\Target;

/**
 * Mock mode (SPEC §7.4). The presets are embedded byte-for-byte from the conformance kit's
 * `fixtures/mock-presets.json` (shipped as `src/mock-presets.json`) and expanded with its rules.
 *
 * @internal
 */
final class Mock
{
    public const PRESETS = ['signed-out', 'none', 'active-monthly', 'one-time', 'cancelled', 'org'];

    /** @var array<string, mixed>|null */
    private static ?array $file = null;

    private function __construct()
    {
    }

    /** @return array<string, mixed> The embedded presets file. */
    public static function file(): array
    {
        if (self::$file === null) {
            $text = file_get_contents(dirname(__DIR__) . '/mock-presets.json');
            $data = is_string($text) ? Util::decode($text) : null;
            if (!is_array($data)) {
                throw new \LogicException('sponsorkit: the embedded mock-presets.json is missing or invalid');
            }
            self::$file = $data;
        }
        return self::$file;
    }

    /**
     * Validate the `mock` option: a preset name or `['contributions' => [...]]`.
     *
     * @return string|list<Contribution> A preset name, or custom contributions.
     * @throws SponsorkitError invalid_config
     */
    public static function parseOption(mixed $value): string|array
    {
        if (is_string($value)) {
            if (!in_array($value, self::PRESETS, true)) {
                throw new SponsorkitError(
                    SponsorkitError::INVALID_CONFIG,
                    "Unknown mock preset \"{$value}\" (expected one of " . implode(', ', self::PRESETS) . ')',
                );
            }
            return $value;
        }
        if (is_array($value) && array_key_exists('contributions', $value) && is_array($value['contributions'])) {
            try {
                return array_map(
                    static fn (mixed $c): Contribution => $c instanceof Contribution ? $c : Contribution::fromArray($c),
                    array_values($value['contributions']),
                );
            } catch (\UnexpectedValueException $e) {
                throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'Invalid mock contribution: ' . $e->getMessage(), previous: $e);
            }
        }
        throw new SponsorkitError(SponsorkitError::INVALID_CONFIG, 'mock must be a preset name or [\'contributions\' => [...]]');
    }

    /**
     * The result mock mode returns for a canonical target set.
     *
     * @param list<Target> $targets
     * @param string|list<Contribution> $mock
     */
    public static function result(array $targets, string|array $mock): ContributionResult
    {
        $first = $targets[0];
        $file = self::file();
        if (is_array($mock)) {
            $signedIn = true;
            $contributions = $mock;
        } else {
            $preset = $file['presets'][$mock];
            $signedIn = (bool) $preset['signedIn'];
            $contributions = array_map(
                static fn (mixed $c): Contribution => Contribution::fromArray(self::expand($c, $first)),
                $preset['contributions'],
            );
        }
        return new ContributionResult(
            signedIn: $signedIn,
            disabled: false,
            mock: true,
            targets: array_map('strval', $targets),
            supporter: $signedIn ? Supporter::fromArray(self::expand($file['supporter'], $first)) : null,
            contributions: $contributions,
            fetchedAt: null,
            stale: false,
            fromCache: false,
        );
    }

    /**
     * The contribution `openCheckout()` simulates in mock mode.
     *
     * @param list<Target> $targets
     */
    public static function checkoutContribution(
        array $targets,
        ?string $provider,
        ?int $amount,
        ?string $currency,
        ?string $frequency,
    ): Contribution {
        $first = $targets[0];
        foreach ($targets as $t) {
            if ($t->provider === $provider) {
                $first = $t;
                break;
            }
        }
        $freq = $frequency ?? 'monthly';
        $oneTime = $freq === 'one_time';
        /** @var array<string, mixed> $data */
        $data = self::expand(self::file()['checkout'], $first);
        $data['amount'] = ['value' => $amount ?? 500, 'currency' => $currency ?? 'USD'];
        $data['frequency'] = $freq;
        $data['kind'] = $oneTime ? 'one_time' : 'recurring';
        $data['status'] = $oneTime ? 'paid' : 'active';
        return Contribution::fromArray($data);
    }

    private static function expand(mixed $template, Target $first): mixed
    {
        if (is_string($template)) {
            return str_replace(['{provider}', '{target}'], [$first->provider, (string) $first], $template);
        }
        if (is_array($template)) {
            return array_map(static fn (mixed $v): mixed => self::expand($v, $first), $template);
        }
        return $template;
    }
}
