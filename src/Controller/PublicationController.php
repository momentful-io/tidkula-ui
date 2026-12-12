<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Controller;

use App\Configuration\Settings;
use App\Http\QueryParameters;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Browse\BrowseOrder;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Search\SearchRequest;

final class PublicationController extends AbstractController
{
    public function __construct(
        private readonly BrowseApi $browse,
        private readonly Settings $settings,
        private readonly QueryParameters $queries,
    ) {}

    #[Route('/detail/', name: 'tidkula_detail', methods: ['GET'])]
    public function detail(Request $request, SearchApi $search): Response
    {
        $filters = $this->queries->parse($request, ['id', 'page']);
        if (!isset($filters['id'])) {
            throw new BadRequestHttpException();
        }
        $publication = $search->query(SearchRequest::parse('id=' . rawurlencode($filters['id'])))->items[0] ?? null;
        if (null === $publication) {
            throw new NotFoundHttpException();
        }
        $parents = [];
        foreach ($publication->record->relations ?? [] as $relation) {
            if ('https://schema.org/isPartOf' === $relation->predicate) {
                // Only canonical Publication identities can be local parents; arbitrary external targets stay unlinked.
                try {
                    $parent = $search->query(SearchRequest::parse('id=' . rawurlencode($relation->target)))->items[0] ?? null;
                } catch (InvalidQuery) {
                    $parent = null;
                }
                if (null !== $parent) {
                    $parents[] = $parent;
                }
            }
        }
        $contents = $this->browse->page(new BrowseRequest(
            window: $this->queries->window($filters),
            order: BrowseOrder::Chronological,
            partOf: $publication->id,
            pastAfterDays: $this->settings->pastAfterDays,
            timezone: $this->settings->timezone,
        ));
        return $this->render('publication/detail.html.twig', ['publication' => $publication, 'parents' => $parents,
            'contents' => $contents, 'filters' => $filters, 'publisher' => $this->browse->publisher($publication->publisher)]);
    }
}
