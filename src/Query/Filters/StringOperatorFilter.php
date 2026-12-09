<?php declare(strict_types=1);
namespace Xentral\LaravelApi\Query\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\Filters\FiltersExact;

/**
 * Text and id keys, whose payload shows a NULL column as null: isNull matches it and the negations
 * keep it. A flag the payload renders as false belongs to BooleanIntegerFilter.
 *
 * An enum key reads the column the way the payload does: a case stands for every stored code the
 * enum's MAPPING reads as it (its value without a MAPPING), and NULL and every other code read as
 * the default, or as null without one.
 */
class StringOperatorFilter extends FiltersExact
{
    use HasRepeatedFilterKeys;

    private const array ENUM_MEMBERSHIP_OPERATORS = [
        FilterOperator::EQUALS,
        FilterOperator::NOT_EQUALS,
        FilterOperator::IN,
        FilterOperator::NOT_IN,
        FilterOperator::IS_NULL,
        FilterOperator::IS_NOT_NULL,
    ];

    /**
     * @param  list<FilterOperator>  $allowedOperators
     * @param  class-string|null  $enum
     * @param  string|null  $filterName  the key the client sends, which a violation is keyed on; without it the
     *                                   column the filter reads is all a violation can name
     * @param  \UnitEnum|null  $default  the case the payload shows for NULL and for codes the enum does not map
     */
    public function __construct(
        private readonly array $allowedOperators = [],
        private readonly ?string $enum = null,
        private readonly ?string $filterName = null,
        private readonly ?\UnitEnum $default = null,
    ) {
        if ($default !== null && ($enum === null || ! $default instanceof $enum)) {
            throw new \InvalidArgumentException('The default '.$default::class.'::'.$default->name.' is not a case of '.($enum ?? 'the filter, which has no enum').'.');
        }
    }

    public function __invoke(Builder $query, mixed $value, string $property)
    {
        if ($this->applyRepeatedFilters($query, $value, $property)) {
            return;
        }

        if (is_array($value) && isset($value['operator']) && in_array($value['operator'], ['isNull', 'isNotNull'])) {
            $this->applyFilter($query, $value, $property);

            return;
        }

        if ($this->isRelationProperty($query, $property)) {
            $this->withRelationConstraint($query, $value, $property);

            return;
        }

        $this->applyFilter($query, $value, $property);
    }

    protected function withRelationConstraint(Builder $query, mixed $value, string $property): void
    {
        [$relation, $property] = collect(explode('.', $property))
            ->pipe(fn (Collection $parts) => [
                $parts->except(count($parts) - 1)->implode('.'),
                $parts->last(),
            ]);

        $operator = $value['operator'] ?? null;
        $filterOperator = is_string($operator) ? FilterOperator::tryFrom($operator) : null;
        $positiveOperator = $filterOperator?->positiveForm();
        $isNegativeOperator = $positiveOperator !== null && in_array($filterOperator, $this->allowedOperators, true);

        // For EQUALS with array values, create separate whereHas for each value (AND logic)
        // This ensures that e.g. filtering tags with ['demo', 'demo2'] returns only records
        // that have BOTH tags, not records that have at least one of them
        if ($operator === 'equals' && is_array($value['value'] ?? null)) {
            foreach ($value['value'] as $singleValue) {
                $singleFilter = ['operator' => $operator, 'value' => $singleValue];
                $query->whereHas($relation, function (Builder $query) use ($property, $singleFilter) {
                    $this->relationConstraints[] = $property = $query->qualifyColumn($property);
                    $this->applyFilter($query, $singleFilter, $property);
                });
            }

            return;
        }

        if ($isNegativeOperator) {
            $positiveValue = $value;
            $positiveValue['operator'] = $positiveOperator->value;

            $query->whereDoesntHave($relation, function (Builder $query) use ($property, $positiveValue) {
                $this->relationConstraints[] = $property = $query->qualifyColumn($property);
                $this->applyFilter($query, $positiveValue, $property, skipValidation: true);
            });
        } else {
            $query->whereHas($relation, function (Builder $query) use ($property, $value) {
                $this->relationConstraints[] = $property = $query->qualifyColumn($property);
                $this->applyFilter($query, $value, $property);
            });
        }
    }

    private function applyFilter(Builder $query, array $value, string $property, bool $skipValidation = false): void
    {
        try {
            $operator = FilterOperator::from($value['operator']);
        } catch (\Throwable) {
            throw ValidationException::withMessages([$this->violationKey($property) => 'Unsupported filter operator: '.(is_scalar($value['operator']) ? (string) $value['operator'] : gettype($value['operator'])).'. Valid operators are '.implode(', ', array_map(fn ($v) => $v->value, $this->allowedOperators))]);
        }

        if (! $skipValidation && ! in_array($operator, $this->allowedOperators, true)) {
            throw ValidationException::withMessages([$this->violationKey($property) => "Unsupported filter operator: {$operator->value}. Valid operators are ".implode(', ', array_map(fn ($v) => $v->value, $this->allowedOperators))]);
        }

        if ($this->enum !== null && enum_exists($this->enum) && in_array($operator, self::ENUM_MEMBERSHIP_OPERATORS, true)) {
            $this->applyEnumMembership($query, $operator, $value['value'] ?? null, $property);

            return;
        }

        // IS_NULL and IS_NOT_NULL don't require a value
        if (empty($value) && ! in_array($operator, [FilterOperator::IS_NULL, FilterOperator::IS_NOT_NULL])) {
            return;
        }

        // IS_NULL and IS_NOT_NULL don't use the value field
        if (in_array($operator, [FilterOperator::IS_NULL, FilterOperator::IS_NOT_NULL])) {
            // Handle relation properties (e.g., customer.phone)
            if ($this->isRelationProperty($query, $property)) {
                $parts = explode('.', $property);
                $relationProperty = array_pop($parts);
                $relationName = implode('.', $parts);

                $query->where(function (Builder $query) use ($operator, $relationName, $relationProperty) {
                    switch ($operator) {
                        case FilterOperator::IS_NULL:
                            // The complement of isNotNull: no related row carries a value.
                            $query->whereDoesntHave($relationName, function (Builder $query) use ($relationProperty) {
                                $query->whereNotNull($query->qualifyColumn($relationProperty))
                                    ->where($query->qualifyColumn($relationProperty), '!=', '');
                            });
                            break;
                        case FilterOperator::IS_NOT_NULL:
                            $query->whereHas($relationName, function (Builder $query) use ($relationProperty) {
                                $query->whereNotNull($query->qualifyColumn($relationProperty))
                                    ->where($query->qualifyColumn($relationProperty), '!=', '');
                            });
                            break;
                    }
                });
            } else {
                $query->where(function (Builder $query) use ($operator, $property) {
                    switch ($operator) {
                        case FilterOperator::IS_NULL:
                            $query->whereNull($query->qualifyColumn($property))
                                ->orWhere($query->qualifyColumn($property), '');
                            break;
                        case FilterOperator::IS_NOT_NULL:
                            $query->whereNotNull($query->qualifyColumn($property))
                                ->where($query->qualifyColumn($property), '!=', '');
                            break;
                    }
                });
            }

            return;
        }

        // Wrap value in array for processing, but remember if it was originally an array
        $wasArray = is_array($value['value']);
        $value = $this->getInternalValue(Arr::wrap($value['value']), $property);

        // If it wasn't originally an array and we only have one element, extract it
        if (! $wasArray && is_array($value) && count($value) === 1) {
            $value = $value[0];
        }

        $query->where(function (Builder $query) use ($value, $operator, $property) {
            // Handle different operators
            switch ($operator) {
                case FilterOperator::EQUALS:
                    if (is_array($value)) {
                        $query->whereIn($query->qualifyColumn($property), $value);
                    } else {
                        $query->where($query->qualifyColumn($property), $value);
                    }
                    break;
                case FilterOperator::NOT_EQUALS:
                    if (is_array($value)) {
                        $query->whereNotIn($query->qualifyColumn($property), $value);
                    } else {
                        $query->whereNot($query->qualifyColumn($property), $value);
                    }
                    break;
                case FilterOperator::IN:
                    $query->whereIn($query->qualifyColumn($property), Arr::wrap($value));
                    break;
                case FilterOperator::NOT_IN:
                    $query->whereNotIn($query->qualifyColumn($property), Arr::wrap($value));
                    break;
                case FilterOperator::CONTAINS:
                    if (is_array($value)) {
                        foreach ($value as $val) {
                            $query->orWhere($query->qualifyColumn($property), 'like', '%'.$val.'%');
                        }
                    } else {
                        $query->where($query->qualifyColumn($property), 'like', '%'.$value.'%');
                    }
                    break;
                case FilterOperator::NOT_CONTAINS:
                    if (is_array($value)) {
                        foreach ($value as $val) {
                            $query->where($query->qualifyColumn($property), 'not like', '%'.$val.'%');
                        }
                    } else {
                        $query->where($query->qualifyColumn($property), 'not like', '%'.$value.'%');
                    }
                    break;
                case FilterOperator::STARTS_WITH:
                    if (is_array($value)) {
                        foreach ($value as $val) {
                            $query->orWhere($query->qualifyColumn($property), 'like', $val.'%');
                        }
                    } else {
                        $query->where($query->qualifyColumn($property), 'like', $value.'%');
                    }
                    break;
                case FilterOperator::ENDS_WITH:
                    if (is_array($value)) {
                        foreach ($value as $val) {
                            $query->orWhere($query->qualifyColumn($property), 'like', '%'.$val);
                        }
                    } else {
                        $query->where($query->qualifyColumn($property), 'like', '%'.$value);
                    }
                    break;
                case FilterOperator::LESS_THAN:
                    $query->where($query->qualifyColumn($property), '<', $value);
                    break;
                case FilterOperator::LESS_THAN_OR_EQUALS:
                    $query->where($query->qualifyColumn($property), '<=', $value);
                    break;
                case FilterOperator::GREATER_THAN:
                    $query->where($query->qualifyColumn($property), '>', $value);
                    break;
                case FilterOperator::GREATER_THAN_OR_EQUALS:
                    $query->where($query->qualifyColumn($property), '>=', $value);
                    break;
            }

            // isNull reads NULL as "not set", the same as '', so a NULL row matches exactly when '' does.
            // SQL alone never matches it: no comparison holds for NULL, and NOT, NOT IN and NOT LIKE
            // evaluate to unknown on it.
            $values = Arr::wrap($value);
            $emptyMatches = match ($operator) {
                FilterOperator::EQUALS, FilterOperator::IN, FilterOperator::CONTAINS, FilterOperator::STARTS_WITH, FilterOperator::ENDS_WITH => in_array('', $values, true),
                FilterOperator::NOT_EQUALS, FilterOperator::NOT_IN, FilterOperator::NOT_CONTAINS => ! in_array('', $values, true),
                default => false,
            };

            if ($emptyMatches) {
                $query->orWhereNull($query->qualifyColumn($property));
            }
        });

    }

    /**
     * Matches the stored codes of the requested cases, and NULL with every unmapped code when the
     * requested cases include the one those rows read as. Each branch states NULL explicitly, since
     * SQL never matches it with IN and NOT IN.
     */
    private function applyEnumMembership(Builder $query, FilterOperator $operator, mixed $value, string $property): void
    {
        $isNullCheck = in_array($operator, [FilterOperator::IS_NULL, FilterOperator::IS_NOT_NULL], true);

        if ($isNullCheck && $this->isRelationProperty($query, $property)) {
            [$relation, $column] = $this->splitRelationProperty($property);
            $constraint = function (Builder $query) use ($column) {
                $this->relationConstraints[] = $column = $query->qualifyColumn($column);
                $this->applyEnumMembership($query, FilterOperator::IS_NOT_NULL, null, $column);
            };

            $operator === FilterOperator::IS_NOT_NULL
                ? $query->whereHas($relation, $constraint)
                : $query->whereDoesntHave($relation, $constraint);

            return;
        }

        $cases = $isNullCheck ? [] : $this->requestedCases($value, $property);
        $includesUnmapped = $isNullCheck ? $this->default === null : in_array($this->default, $cases, true);
        $isNegated = in_array($operator, [FilterOperator::NOT_EQUALS, FilterOperator::NOT_IN, FilterOperator::IS_NOT_NULL], true);

        $codes = $includesUnmapped
            ? array_values(array_diff($this->storedCodes($this->enumClass()::cases()), $this->storedCodes($cases)))
            : $this->storedCodes($cases);
        $column = $query->qualifyColumn($property);

        if ($includesUnmapped !== $isNegated) {
            $query->where(fn (Builder $query) => $query->whereNull($column)->orWhereNotIn($column, $codes));
        } else {
            $query->whereIn($column, $codes);
        }
    }

    /**
     * A missing or empty value requests no case, as before the filter read code sets.
     *
     * @return list<\UnitEnum>
     */
    private function requestedCases(mixed $value, string $property): array
    {
        $cases = [];

        foreach ($value === null ? [] : Arr::wrap($value) as $single) {
            $case = null;

            foreach ($this->enumClass()::cases() as $candidate) {
                if ((is_string($single) || is_int($single)) && $this->apiValue($candidate) === $single) {
                    $case = $candidate;
                    break;
                }
            }

            if ($case === null) {
                throw ValidationException::withMessages([
                    $this->violationKey($property) => 'Invalid value: '.(is_scalar($single) ? (string) $single : gettype($single)).'. Valid values are: '.implode(', ', array_map($this->apiValue(...), $this->enumClass()::cases())),
                ]);
            }

            $cases[] = $case;
        }

        return $cases;
    }

    /**
     * The codes are strings even where MAPPING keys are integers: MySQL compares a text column with
     * an integer numerically, which reads '' and any non-numeric code as 0.
     *
     * @param  list<\UnitEnum>  $cases
     * @return list<string>
     */
    private function storedCodes(array $cases): array
    {
        $codes = defined($this->enumClass().'::MAPPING')
            ? array_keys(array_filter($this->enumClass()::MAPPING, fn (\UnitEnum $case) => in_array($case, $cases, true)))
            : array_map($this->apiValue(...), $cases);

        return array_map(strval(...), $codes);
    }

    private function apiValue(\UnitEnum $case): int|string
    {
        return $case instanceof \BackedEnum ? $case->value : $case->name;
    }

    /**
     * @return class-string<\UnitEnum>
     */
    private function enumClass(): string
    {
        if ($this->enum === null || ! enum_exists($this->enum)) {
            throw new \LogicException('The filter reads no enum.');
        }

        return $this->enum;
    }

    /**
     * @return array{string, string} the relation path and the column on its last model
     */
    private function splitRelationProperty(string $property): array
    {
        $parts = explode('.', $property);
        $column = array_pop($parts);

        return [implode('.', $parts), $column];
    }

    protected function getInternalValue(string|bool|int|array $value, string $property): string|bool|int|array
    {
        if (is_array($value)) {
            return array_map(fn ($v) => $this->getInternalValue($v, $property), $value);
        }

        if (! $this->enum || ! enum_exists($this->enum)) {
            return $value;
        }

        // If MAPPING const exists, it takes precedence
        if (defined("{$this->enum}::MAPPING")) {
            $map = $this->enum::MAPPING;

            $mappedValue = null;
            foreach ($map as $key => $val) {
                $enumValue = $val instanceof \BackedEnum ? $val->value : $val->name;
                if ($value === $enumValue) {
                    $mappedValue = $key;
                    break;
                }
            }

            if ($mappedValue === null) {
                throw ValidationException::withMessages([
                    $this->violationKey($property) => 'Invalid value: '.$value.'. Valid values are: '.implode(', ', array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : $v->name, $this->enum::cases())),
                ]);
            }

            return $mappedValue;
        }

        // Otherwise, use enum values directly
        $validValues = array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : $v->name, $this->enum::cases());

        if (! in_array($value, $validValues, true)) {
            throw ValidationException::withMessages([
                $this->violationKey($property) => 'Invalid value: '.$value.'. Valid values are: '.implode(', ', $validValues),
            ]);
        }

        return $value;
    }

    public function allowedOperators(): array
    {
        return $this->allowedOperators;
    }

    public function enum(): ?string
    {
        return $this->enum;
    }

    public function default(): ?\UnitEnum
    {
        return $this->default;
    }

    private function violationKey(string $property): string
    {
        return $this->filterName ?? $property;
    }
}
