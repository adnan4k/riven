<?php

namespace Riven\Faking;

use Riven\Scanner\RouteScanner;
use RuntimeException;
use Throwable;

/**
 * Request bodies for one route, generated from its validation rules
 * (FormRequest, or inline validate() in the action).
 * Shared by `php artisan riven:fake-body` and the dashboard.
 */
class RouteBodies
{
    public const MAX = 500;

    public function __construct(
        private RouteScanner $scanner,
        private BodyFaker $faker,
    ) {}

    /**
     * @return array{route_id: string, form_request: ?string, bodies: list<object>, invalid: int, errors: object, warnings: list<string>}
     *
     * @throws RuntimeException with a message meant for the user
     */
    public function generate(string $id, int $count): array
    {
        if ($count < 1 || $count > self::MAX) {
            throw new RuntimeException('--count must be between 1 and '.self::MAX);
        }

        try {
            $found = $this->scanner->rawRules($id);
        } catch (Throwable $e) {
            throw new RuntimeException("The rules for {$id} need a live request: {$e->getMessage()}", previous: $e);
        }
        if ($found === null) {
            $known = collect($this->scanner->scan()['routes'])->contains('id', $id);
            throw new RuntimeException($known
                ? "{$id} has no validation rules (no FormRequest, and no \$request->validate([...]) Riven can read), so there is nothing to generate a body from."
                : "No route with id \"{$id}\" (see php artisan riven:scan).");
        }
        $raw = $found['rules'];
        $formRequest = $found['form_request'];

        $bodies = [];
        $invalid = 0;
        $errors = [];
        $warnings = [];
        for ($i = 0; $i < $count; $i++) {
            $result = $this->faker->make($raw);
            $bodies[] = (object) $result['body']; // {} rather than [] when empty
            if ($result['errors'] !== []) {
                $invalid++;
                $errors += $result['errors'];
            }
            $warnings = [...$warnings, ...$result['warnings']];
        }

        return [
            'route_id' => $id,
            'form_request' => $formRequest,
            'bodies' => $bodies,
            'invalid' => $invalid,   // bodies that still fail validation
            'errors' => (object) $errors, // field => messages, from those bodies
            'warnings' => array_values(array_unique($warnings)),
        ];
    }
}
