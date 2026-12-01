<?php

declare(strict_types=1);

namespace SilaSeo\Statamic\GraphQL;

use Rebing\GraphQL\Support\Type;
use Statamic\Facades\GraphQL;

class HreflangType extends Type
{
    public const NAME = 'SilaSeoHreflang';

    protected $attributes = ['name' => self::NAME];

    public function fields(): array
    {
        return [
            'hreflang' => ['type' => GraphQL::nonNull(GraphQL::string())],
            'href' => ['type' => GraphQL::nonNull(GraphQL::string())],
        ];
    }
}
