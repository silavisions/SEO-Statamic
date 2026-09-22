<?php

declare(strict_types=1);

namespace SilaSeo\Core\Schema\Types;

/**
 * schema.org/Blog — a blog listing page. Individual posts are {@see BlogPosting}.
 */
final class Blog extends AbstractSchemaType
{
    public function __construct(string $name)
    {
        $this->set('name', $name);
    }

    public function type(): string
    {
        return 'Blog';
    }

    public function description(?string $description): static
    {
        return $this->set('description', $description);
    }

    /**
     * @param string|list<string>|null $image
     */
    public function image(string|array|null $image): static
    {
        return $this->set('image', $image);
    }

    public function url(?string $url): static
    {
        return $this->set('url', $url);
    }

    public function publisherId(?string $id): static
    {
        return $this->set('publisher', $id === null ? null : ['@id' => $id]);
    }
}
