<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Configuration;

use InvalidArgumentException;
use Tidkula\Core\Api\Publication\Structure;
use Tidkula\Core\Api\Search\SearchRequest;

final readonly class Category
{
    public Structure $structure;
    /** @param list<string> $excluded */
    public function __construct(
        public string $slug,
        public string $label,
        public string $description,
        string $structure,
        public string $type,
        public array $excluded = [],
        public ?string $singularLabel = null,
        public string $browseLabel = 'directory.browse',
        public string $emptyMessage = 'directory.no_publications',
    ) {
        if (!preg_match('/\A[a-z][a-z0-9-]*\z/D', $slug) || '' === trim($label) || '' === trim($description)
            || (null !== $singularLabel && '' === trim($singularLabel))) {
            throw new InvalidArgumentException('Categories need a slug, label and description.');
        }
        $this->structure = Structure::from($structure);
        SearchRequest::parse('type=' . rawurlencode($type));
        foreach ($excluded as $uri) {
            SearchRequest::parse('type=' . rawurlencode($uri));
        }
    }
}
