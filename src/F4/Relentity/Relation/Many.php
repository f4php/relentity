<?php

declare(strict_types=1);

namespace F4\Relentity\Relation;

use F4\DB\{
    Fragment,
    QueryBuilderInterface,
};

use F4\Relentity\{
    ActionType,
    Relation\AbstractRelation,
    Relation\RelationInterface,
};

class Many extends AbstractRelation implements RelationInterface {

    protected const array SUPPORTED_ACTIONS = [
        ActionType::Aggregate, // a list of group rows, or of the single row of an ungrouped aggregate
        ActionType::Fetch,
    ];

    public function appendJoinExpression(QueryBuilderInterface $query, string $alias): QueryBuilderInterface {
        $target = $this->buildTarget($alias);
        return static::buildJoinLateralQuery(
            query: $query,
            alias: $alias,
            sourceTableName: $this->source->getTableName(),
            rows: new Fragment('jsonb_agg(to_jsonb({#::#}.*)) AS {#::#}', [
                Target::alias(),
                Target::rows(),
            ]),
            targetQuery: $target->asQuery(),
        );
    }
}
