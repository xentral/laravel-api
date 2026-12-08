<?php declare(strict_types=1);
namespace Xentral\LaravelApi\Query\Filters;

use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\AllowedFilter;

class QueryFilter
{
    public function __construct(
        public string $name,
        public array $allowedOperators = [FilterOperator::EQUALS],
        public ?string $internalName = null,
    ) {}

    public static function identifier(string $name = 'id', ?string $internalName = null): AllowedFilter
    {
        return AllowedFilter::custom(
            $name,
            new StringOperatorFilter(FilterOperator::ID, filterName: $name),
            $internalName,
        );
    }

    /**
     * Filters by id where the target is a predicate rather than a column.
     *
     * `$apply` receives the query and a non-empty list of ints, and constrains the
     * query to rows matching any of those ids. Operators, validation and negation
     * are handled by the filter.
     *
     * @param  callable(Builder, non-empty-list<int>): mixed  $apply
     */
    public static function identifierCallback(string $name, callable $apply, IdFilterTarget $target): AllowedFilter
    {
        return AllowedFilter::custom(
            $name,
            new IdCallbackFilter(\Closure::fromCallable($apply), $target, $name),
        );
    }

    public static function date(string $name, ?string $internalName = null): AllowedFilter
    {
        return AllowedFilter::custom(
            $name,
            new DateOperatorFilter($name),
            $internalName,
        );
    }

    public static function datetime(string $name, ?string $internalName = null): AllowedFilter
    {
        return AllowedFilter::custom(
            $name,
            new DateTimeOperatorFilter($name),
            $internalName,
        );
    }

    public static function string(string $name, ?string $internalName = null, ?string $enum = null): AllowedFilter
    {
        return AllowedFilter::custom(
            $name,
            new StringOperatorFilter(FilterOperator::TEXT, $enum, $name),
            $internalName,
        );
    }

    /**
     * Filter for an enum-backed key. Unlike string(enum:), the key accepts
     * only the four operators EnumFilter documents.
     *
     * $operators widens that set for a nullable enum column, mirroring the
     * operators argument the EnumFilter attribute already takes on the spec
     * side. isNull then matches NULL and every stored code the enum does
     * not map: the rows a cast without a default shows as null.
     *
     * $default is the case the payload shows for NULL and for codes the
     * enum does not map, as the column's cast reads them; filtering on it
     * matches those rows, and isNull matches none.
     *
     * @param  array<int, FilterOperator>  $operators
     */
    public static function enum(
        string $name,
        string $enum,
        ?string $internalName = null,
        array $operators = FilterOperator::ENUM,
        ?\UnitEnum $default = null,
    ): AllowedFilter {
        return AllowedFilter::custom(
            $name,
            new StringOperatorFilter($operators, $enum, $name, $default),
            $internalName,
        );
    }

    public static function number(string $name, ?string $internalName = null): AllowedFilter
    {
        return AllowedFilter::custom(
            $name,
            new NumberOperatorFilter($name),
            $internalName,
        );
    }

    /**
     * A flag is matched the way the payload shows it, which casts NULL to false: comparing the
     * column with true or false would leave NULL out of both.
     */
    public static function boolean(string $name, ?string $internalName = null): AllowedFilter
    {
        return self::booleanInteger($name, $internalName);
    }

    public static function booleanInteger(string $name, ?string $internalName = null): AllowedFilter
    {
        return AllowedFilter::custom($name, new BooleanIntegerFilter($name), $internalName);
    }

    public function make(
        string $name,
        array $allowedOperators = [],
        ?string $internalName = null,
        ?string $enum = null,
    ): AllowedFilter {
        $operators = empty($allowedOperators) ? FilterOperator::cases() : $allowedOperators;

        return AllowedFilter::custom(
            $name,
            new StringOperatorFilter($operators, $enum, $name),
            $internalName,
        );
    }
}
