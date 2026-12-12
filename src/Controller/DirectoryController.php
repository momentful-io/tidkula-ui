<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Controller;

use App\Configuration\Settings;
use App\Http\QueryParameters;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Publication\Structure;

final class DirectoryController extends AbstractController
{
    public function __construct(
        private readonly BrowseApi $browse,
        private readonly Settings $settings,
        private readonly QueryParameters $queries,
    ) {}

    #[Route('/browse/', name: 'tidkula_browse', methods: ['GET'])]
    public function browse(Request $request): Response
    {
        $this->queries->parse($request, []);
        return $this->render('directory/index.html.twig');
    }

    #[Route('/collections/', name: 'tidkula_collections', methods: ['GET'])]
    #[Route('/collections/{category}/', name: 'tidkula_collection_category', methods: ['GET'])]
    public function collections(Request $request, ?string $category = null): Response
    {
        return $this->listing($request, Structure::Collection, $category, null === $category ? 'tidkula_collections' : 'tidkula_collection_category');
    }

    #[Route('/entries/', name: 'tidkula_entries', methods: ['GET'])]
    #[Route('/entries/{category}/', name: 'tidkula_entry_category', methods: ['GET'])]
    public function entries(Request $request, ?string $category = null): Response
    {
        return $this->listing($request, Structure::Entry, $category, null === $category ? 'tidkula_entries' : 'tidkula_entry_category');
    }

    private function listing(Request $request, Structure $structure, ?string $category, string $route): Response
    {
        $filters = $this->queries->parse($request, ['publisher', 'sort', 'page']);
        $selected = null === $category ? null : ($this->settings->category($category) ?? throw new NotFoundHttpException());
        if (null !== $selected && $selected->structure !== $structure) {
            throw new NotFoundHttpException();
        }
        $order = $this->queries->order($filters['sort'] ?? ($structure === Structure::Collection ? 'name' : 'date'));
        $result = $this->browse->page(new BrowseRequest(
            window: $this->queries->window($filters),
            order: $order,
            structure: $structure,
            type: $selected?->type,
            excludedTypes: $selected->excluded ?? [],
            publisher: $filters['publisher'] ?? null,
            hidePast: Structure::Entry === $structure && $this->settings->hidePast,
            pastAfterDays: $this->settings->pastAfterDays,
            timezone: $this->settings->timezone,
        ));
        return $this->render('directory/publications.html.twig', ['heading' => $selected->label ?? (Structure::Collection === $structure ? 'directory.collections' : 'directory.entries'),
            'emptyMessage' => $selected->emptyMessage ?? (Structure::Collection === $structure ? 'directory.no_collections' : 'directory.no_entries'),
            'result' => $result, 'filters' => $filters, 'sort' => $order->value, 'route' => $route, 'routeParameters' => null === $category ? [] : ['category' => $category]]);
    }
}
