<?php

declare(strict_types=1);

namespace ExeGeseIT\DoctrineQuerySearchHelper\Builder;

use Doctrine\ORM\Query\Expr\Composite;
use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\QueryBuilder;
use ExeGeseIT\DoctrineQuerySearchHelper\FilterExprFn;
use ExeGeseIT\DoctrineQuerySearchHelper\SearchHelper;
use ExeGeseIT\DoctrineQuerySearchHelper\ValueObject\SortCriteria;

/**
 * Constructeur de clauses DQL pour la construction de requêtes Doctrine ORM.
 *
 * Cette classe ne contient que les spécificités ORM. L'algorithme commun de
 * construction des clauses WHERE est porté par AbstractDoctrineClauseBuilder.
 *
 * @extends AbstractDoctrineClauseBuilder<QueryBuilder>
 * @see \ExeGeseIT\DoctrineQuerySearchHelper\Tests\Builder\DQLClauseBuilderTest
 */
class DQLClauseBuilder extends AbstractDoctrineClauseBuilder
{
    private static ?bool $ormAcceptsSortDirectionEnum = null;

    public function __construct(
        private readonly QueryBuilder $queryBuilder,
    ) {}

    protected function getWrappedQueryBuilder(): QueryBuilder
    {
        return $this->queryBuilder;
    }

    protected function createAndComposite(): Composite
    {
        return $this->queryBuilder->expr()
            ->andX();
    }

    protected function createOrComposite(): Composite
    {
        return $this->queryBuilder->expr()
            ->orX();
    }

    protected function addToComposite(\Stringable $stringable, string|\Stringable $expression): Composite
    {
        /** @var Composite $stringable */
        $stringable->add($expression);

        return $stringable;
    }

    protected function andWhere(string|\Stringable $expression): void
    {
        $this->queryBuilder->andWhere($expression);
    }

    protected function orWhere(string|\Stringable $expression): void
    {
        $this->queryBuilder->orWhere($expression);
    }

    protected function setParameter(string $name, mixed $value): void
    {
        $this->queryBuilder->setParameter($name, $value);
    }

    protected function buildExpression(
        string $field,
        string $parameter,
        FilterExprFn $filterExprFn,
        bool $escapedLike = false,
    ): string {
        $expression = match ($filterExprFn) {
            FilterExprFn::IsNull,
            FilterExprFn::IsNotNull => $this->queryBuilder->expr()->{$filterExprFn->value}($field),
            default => $this->queryBuilder->expr()
                ->{$filterExprFn->value}($field, $parameter),
        };

        if ($escapedLike && in_array($filterExprFn, [FilterExprFn::Like, FilterExprFn::NotLike], true)) {
            return sprintf("%s ESCAPE '%s'", $expression, SearchHelper::LIKE_ESCAPE_CHARACTER);
        }

        return (string) $expression;
    }

    protected function initializeOrderBy(?string $paginatorSort): void
    {
        $sorts = $this->normalizePaginatorSort($paginatorSort ?? '');

        if ([] === $sorts) {
            return;
        }

        $initialOrder = $this->queryBuilder->getDQLPart('orderBy');

        if (!is_iterable($initialOrder)) {
            $initialOrder = [$initialOrder];
        }

        $this->queryBuilder->resetDQLPart('orderBy');

        foreach ($sorts as $sort) {
            $this->addSortCriteria($sort);
        }

        /** @var OrderBy $sort */
        foreach ($initialOrder as $sort) {
            $this->queryBuilder->addOrderBy($sort);
        }
    }

    /**
     * Direction de tri : enum \SortDirection (PHP 8.6, polyfillé en deçà) dès doctrine/orm 3.7,
     * où les chaînes sont dépréciées, et seule forme acceptée par doctrine/orm 4 ;
     * chaîne ('ASC'|'DESC') pour doctrine/orm 3.0–3.6.
     */
    private function addSortCriteria(SortCriteria $sort): void
    {
        if (!$this->ormAcceptsSortDirectionEnum()) {
            $this->queryBuilder->addOrderBy($sort->field, $sort->direction);

            return;
        }

        $this->queryBuilder->addOrderBy(
            $sort->field,
            'DESC' === $sort->direction ? \SortDirection::Descending : \SortDirection::Ascending,
        );
    }

    /**
     * Inspecte la signature de QueryBuilder::addOrderBy() plutôt que l'existence de l'enum :
     * \SortDirection existe aussi avec doctrine/orm < 3.7 (PHP 8.6 natif ou symfony/polyfill-php86).
     */
    private function ormAcceptsSortDirectionEnum(): bool
    {
        if (null === self::$ormAcceptsSortDirectionEnum) {
            $parameters = (new \ReflectionMethod(QueryBuilder::class, 'addOrderBy'))->getParameters();

            self::$ormAcceptsSortDirectionEnum = str_contains((string) ($parameters[1] ?? null)?->getType(), 'SortDirection');
        }

        return self::$ormAcceptsSortDirectionEnum;
    }
}
