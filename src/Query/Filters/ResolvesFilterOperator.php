<?php declare(strict_types=1);
namespace Xentral\LaravelApi\Query\Filters;

use Illuminate\Validation\ValidationException;

/**
 * Reads the operator of a filter entry the same way for every filter: it is one of the key's
 * operators, or the request is answered with one message on the key. A missing or empty operator
 * is no operator; nothing falls back to equals.
 */
trait ResolvesFilterOperator
{
    /**
     * @template TOperator of FilterOperator
     *
     * @param  list<TOperator>  $allowedOperators
     * @return TOperator
     */
    protected function resolveOperator(mixed $operator, array $allowedOperators, string $violationKey): FilterOperator
    {
        $resolved = is_string($operator) ? FilterOperator::tryFrom($operator) : null;

        if ($resolved === null || ! in_array($resolved, $allowedOperators, true)) {
            throw ValidationException::withMessages([
                $violationKey => sprintf(
                    'Unsupported filter operator: %s. Valid operators are %s',
                    is_scalar($operator) ? (string) $operator : gettype($operator),
                    implode(', ', array_map(fn (FilterOperator $allowed) => $allowed->value, $allowedOperators)),
                ),
            ]);
        }

        return $resolved;
    }
}
