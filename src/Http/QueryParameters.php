<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Http;

use App\Configuration\Settings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Tidkula\Core\Api\Browse\BrowseOrder;
use Tidkula\Core\Api\Browse\PageWindow;

final readonly class QueryParameters
{
    public function __construct(private Settings $settings) {}

    /** @param list<string> $allowed
     * @return array<string,string> */
    public function parse(Request $request, array $allowed): array
    {
        $result = [];
        $seen = [];
        foreach (explode('&', (string) $request->server->get('QUERY_STRING', '')) as $pair) {
            if ('' === $pair) {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (preg_match('/%(?![0-9a-f]{2})/i', $pair)) {
                throw new BadRequestHttpException();
            }
            $key = urldecode($key);
            $value = urldecode($value);
            if (!in_array($key, $allowed, true) || isset($seen[$key]) || strlen($value) > 8192
                || !mb_check_encoding($value, 'UTF-8')) {
                throw new BadRequestHttpException();
            }
            $seen[$key] = true;
            if ('' !== trim($value)) {
                $result[$key] = trim($value);
            }
        }
        return $result;
    }
    /** @param array<string,string> $filters */
    public function window(array $filters, bool $search = false): PageWindow
    {
        $page = $filters['page'] ?? '1';
        if (!preg_match('/\A[1-9][0-9]*\z/D', $page) || strlen($page) > 9) {
            throw new BadRequestHttpException();
        }
        return new PageWindow(
            (int) $page,
            $search ? $this->settings->searchPerPage : $this->settings->listPerPage,
            $search ? $this->settings->searchMaxPages : $this->settings->listMaxPages,
        );
    }
    public function order(string $value): BrowseOrder
    {
        $order = BrowseOrder::tryFrom($value);
        if (null === $order || BrowseOrder::Chronological === $order) {
            throw new BadRequestHttpException();
        }
        return $order;
    }
}
