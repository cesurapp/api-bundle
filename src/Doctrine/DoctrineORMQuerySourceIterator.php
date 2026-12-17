<?php

namespace Cesurapp\ApiBundle\Doctrine;

use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\QueryBuilder;
use Sonata\Exporter\Source\AbstractPropertySourceIterator;

/**
 * Reads a list for export in pages on the root entity's identifier, newest first: each page is a short query of its
 * own, so the list never sits whole in memory, and between two pages the worker serves its other requests. The list's
 * filters stay; its sort does not.
 *
 * A page is read as arrays (getArrayResult), not entities: nothing is mapped to objects or enters the unit of work. A
 * column is the root's field of its name (external_id → externalId); a joined and selected relation is an array, one
 * not selected is not in the row. A column's exporter gets that value and the whole row, so a relation, or a value
 * the row does not hold, is written by the exporter.
 */
class DoctrineORMQuerySourceIterator extends AbstractPropertySourceIterator
{
    /**
     * @param array<string> $fields    Fields to export
     * @param bool          $fetchJoin a join can repeat a root row: a page is taken over distinct root ids
     */
    public function __construct(
        private readonly QueryBuilder $builder,
        array $fields,
        private readonly array $fieldTemplate,
        private readonly bool $fetchJoin = false,
        private readonly int $pageSize = 1000,
    ) {
        parent::__construct($fields);
    }

    public function rewind(): void
    {
        $this->iterator = $this->pages();
        $this->iterator->rewind();
    }

    private function pages(): \Generator
    {
        $builder = clone $this->builder;
        $alias = $builder->getRootAliases()[0];
        $meta = $builder->getEntityManager()->getClassMetadata($builder->getRootEntities()[0]);
        $id = $meta->getSingleIdentifierFieldName();
        $type = $meta->getTypeOfField($id) ?? 'string';
        $builder->orderBy("$alias.$id", \SortDirection::Descending);

        $paginator = new QueryPaginator($this->fetchJoin);
        $last = null;
        do {
            $page = clone $builder;
            if (null !== $last) {
                $page->andWhere("$alias.$id < :__export_last")->setParameter('__export_last', $last, $type);
            }

            $rows = $paginator->items($page->getQuery()->setHydrationMode(AbstractQuery::HYDRATE_ARRAY), 0, $this->pageSize);
            foreach ($rows as $row) {
                $last = $row[$id] ?? throw new \LogicException('An export pages on the root identifier: every row must carry it.');

                yield $row;
            }

            // The worker's other requests run here: usleep yields under Swoole's hooks
            usleep(1000);
        } while (count($rows) === $this->pageSize);
    }

    protected function getCurrentData(object|array $current): array
    {
        if (!\is_array($current)) {
            throw new \LogicException('An export reads its pages as arrays.');
        }

        $data = [];
        foreach ($this->fields as $key => $field) {
            $name = \is_string($key) ? $key : $field;
            $value = $current[lcfirst(str_replace('_', '', ucwords($field, '_')))] ?? null;
            $exporter = $this->fieldTemplate[$name]['exporter'] ?? null;

            $data[$name] = $this->getValue($exporter ? $exporter($value, $current) : $value);
        }

        return $data;
    }

    /**
     * A date as the database holds it, in UTC: 2026-11-29 13:02:03.
     */
    protected function getValue(mixed $value): bool|int|float|string|null
    {
        return $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
            : parent::getValue($value);
    }
}
