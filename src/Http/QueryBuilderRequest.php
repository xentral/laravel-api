<?php declare(strict_types=1);
namespace Xentral\LaravelApi\Http;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Xentral\LaravelApi\Query\Filters\FilterGroup;
use Xentral\LaravelApi\Query\Filters\FilterGroupOperator;

class QueryBuilderRequest extends \Spatie\QueryBuilder\QueryBuilderRequest
{
    /**
     * How deep filter groups may nest, the outermost group counting as level
     * one. A recursive wire format is unbounded by nature, so the parser needs
     * a limit that does not depend on the client being well behaved.
     */
    public const MAX_GROUP_DEPTH = 5;

    public function filters(): Collection
    {
        $group = $this->filterGroup();

        if ($group !== null) {
            $filters = collect();
            $this->collectConditions($group, $filters);

            return $filters;
        }

        try {
            $filters = collect();

            foreach ($this->rawFilterParts() as $filter) {
                $this->assertFilterCondition($filter);

                $this->mergeFilterValue($filters, $filter['key'], [
                    'operator' => $filter['op'],
                    'value' => $this->getFilterValue($filter['value'] ?? null),
                ]);
            }

            return $filters;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['filter' => 'Invalid filter format.']);
        }
    }

    /**
     * The requested filter as a boolean group, or null when the request uses
     * the flat filter list - which is an implicit `and` group.
     */
    public function filterGroup(): ?FilterGroup
    {
        $filterParts = $this->rawFilterParts();

        return $this->isGroupShape($filterParts) ? $this->parseGroup($filterParts) : null;
    }

    /**
     * The filter parameter as an array, in whichever wire form it arrived:
     * a deepObject, or a JSON string for clients such as SwaggerUI.
     *
     * @return array<mixed>
     */
    private function rawFilterParts(): array
    {
        $filterParameterName = config('query-builder.parameters.filter', 'filter');

        $filterParts = $this->getRequestData($filterParameterName, []);

        if (is_string($filterParts)) {
            try {
                $filterParts = json_decode($filterParts, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return [];
            }

            if (isset($filterParts['key'])) {
                // A single filter object is shorthand for a one element list.
                $filterParts = [$filterParts];
            }
        }

        if (! is_array($filterParts)) {
            throw ValidationException::withMessages(['filter' => 'Invalid filter format.']);
        }

        return $filterParts;
    }

    /**
     * A group carries its conditions under `conditions`; the `key` guard keeps
     * a single filter object that happens to filter on a `conditions` field
     * out of the group path.
     *
     * @param  array<mixed>  $filterParts
     */
    private function isGroupShape(array $filterParts): bool
    {
        return array_key_exists('conditions', $filterParts) && ! array_key_exists('key', $filterParts);
    }

    /** @param array<mixed> $filterParts */
    private function parseGroup(array $filterParts, int $depth = 1): FilterGroup
    {
        if ($depth > self::MAX_GROUP_DEPTH) {
            throw ValidationException::withMessages(['filter' => sprintf(
                'Filter groups nest to at most %d levels.',
                self::MAX_GROUP_DEPTH,
            )]);
        }

        $validOperators = implode(', ', array_column(FilterGroupOperator::cases(), 'value'));

        if (! array_key_exists('op', $filterParts)) {
            throw ValidationException::withMessages([
                'filter' => 'A filter group requires an operator. Valid operators are '.$validOperators.'.',
            ]);
        }

        $operator = $filterParts['op'];
        $groupOperator = is_string($operator) ? FilterGroupOperator::tryFrom($operator) : null;

        if ($groupOperator === null) {
            throw ValidationException::withMessages(['filter' => sprintf(
                'Invalid filter group operator: %s. Valid operators are %s.',
                is_scalar($operator) ? (string) $operator : gettype($operator),
                $validOperators,
            )]);
        }

        if (array_diff_key($filterParts, array_flip(['op', 'conditions'])) !== []) {
            throw ValidationException::withMessages(['filter' => 'Invalid filter format.']);
        }

        $conditions = $filterParts['conditions'];

        if (! is_array($conditions) || $conditions === []) {
            throw ValidationException::withMessages(['filter' => 'A filter group requires at least one condition.']);
        }

        if (! array_is_list($conditions)) {
            throw ValidationException::withMessages(['filter' => 'Invalid filter format.']);
        }

        $parsedConditions = [];

        foreach ($conditions as $condition) {
            if (is_array($condition) && array_key_exists('conditions', $condition)) {
                if (array_key_exists('key', $condition)) {
                    // Ambiguous: a triple and a group at once. Guessing which
                    // one was meant would silently drop half the condition.
                    throw ValidationException::withMessages(['filter' => 'Invalid filter format.']);
                }

                $parsedConditions[] = $this->parseGroup($condition, $depth + 1);

                continue;
            }

            $this->assertFilterCondition($condition);

            $parsedConditions[] = [
                'key' => $condition['key'],
                'filter' => [
                    'operator' => $condition['op'],
                    'value' => $this->getFilterValue($condition['value'] ?? null),
                ],
            ];
        }

        return new FilterGroup($groupOperator, $parsedConditions);
    }

    /**
     * Every condition in the tree, at any depth, merged into the flat filter
     * collection the allowed filters are validated and matched against.
     *
     * @param  Collection<string, mixed>  $filters
     */
    private function collectConditions(FilterGroup $group, Collection $filters): void
    {
        foreach ($group->conditions as $condition) {
            if ($condition instanceof FilterGroup) {
                $this->collectConditions($condition, $filters);

                continue;
            }

            $this->mergeFilterValue($filters, $condition['key'], $condition['filter']);
        }
    }

    /**
     * The filter triples among a group's direct conditions, collapsed the same
     * way the flat filter list is. Sub-groups are skipped: they are applied in
     * closures of their own rather than through the collapsed collection.
     *
     * @param  list<array{key: string, filter: array{operator: string, value: mixed}}|FilterGroup>  $conditions
     * @return Collection<string, mixed>
     */
    public function collapseConditions(array $conditions): Collection
    {
        $filters = collect();

        foreach ($conditions as $condition) {
            if ($condition instanceof FilterGroup) {
                continue;
            }

            $this->mergeFilterValue($filters, $condition['key'], $condition['filter']);
        }

        return $filters;
    }

    /**
     * A condition is refused before any filter sees it unless it names a string key and an operator
     * that is a non-empty string. Without a key it reaches no filter, so it is a malformed filter.
     * An operator of any other type is refused on the key: filters, the package's and those an
     * application writes, then only ever compare strings. Whether the key offers the operator is
     * still for its filter to judge.
     *
     * @phpstan-assert array{key: string, op: non-empty-string, value?: mixed} $condition
     */
    private function assertFilterCondition(mixed $condition): void
    {
        if (! is_array($condition)
            || ! isset($condition['key']) || ! is_string($condition['key'])
            || ! array_key_exists('op', $condition)) {
            throw ValidationException::withMessages(['filter' => 'Invalid filter format.']);
        }

        $operator = $condition['op'];

        if (! is_string($operator) || $operator === '') {
            throw ValidationException::withMessages([$condition['key'] => sprintf(
                'Unsupported filter operator: %s. The operator must be a non-empty string.',
                $operator === '' ? '""' : get_debug_type($operator),
            )]);
        }
    }

    /**
     * A key that appears more than once collapses into a list of filter values,
     * which the filters apply in turn.
     *
     * @param  Collection<string, mixed>  $filters
     * @param  array{operator: string, value: mixed}  $filterValue
     */
    private function mergeFilterValue(Collection $filters, string $key, array $filterValue): void
    {
        if (! $filters->has($key)) {
            $filters->put($key, $filterValue);

            return;
        }

        $existing = $filters->get($key);

        $filters->put($key, isset($existing[0])
            ? array_merge($existing, [$filterValue])
            : [$existing, $filterValue]);
    }

    public function sorts(): Collection
    {
        $sortParameterName = config('query-builder.parameters.sort', 'sort');

        $sortParts = $this->getRequestData($sortParameterName);
        if (! empty($sortParts)) {
            if (is_string($sortParts)) {
                $sortParts = explode(static::getSortsArrayValueDelimiter(), $sortParts);
            }
        }
        if (empty($sortParts)) {
            $sortParts = $this->collect('order')
                ->map(fn (array $o) => $o['dir'] === 'asc' ? $o['field'] : '-'.$o['field'])
                ->toArray();
        }

        if (is_string($sortParts)) {
            $sortParts = explode(static::getSortsArrayValueDelimiter(), $sortParts);
        }

        return collect($sortParts)->filter();
    }
}
