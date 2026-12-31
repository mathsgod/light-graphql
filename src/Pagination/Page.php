<?php

declare(strict_types=1);

namespace Light\GraphQL\Pagination;

use GraphQL\Exception\UserError;

/** Accept arrays or an immutable countable query implementing offset and limit. */
final class Page
{
    private ?int $count = null;
    private ?array $rows = null;

    public function __construct(private iterable $query, private int $page, private int $limit, private int $maxRows = 100000) {}

    public function items(): array
    {
        $offset = ($this->page - 1) * $this->limit;
        if ($this->rows !== null) {
            return $this->rows;
        }
        if (is_array($this->query)) {
            if (min($this->limit, count($this->query) - $offset) > $this->maxRows) {
                throw new UserError('Page row limit exceeded');
            }
            return $this->rows = array_slice($this->query, $offset, $this->limit);
        }
        if (!is_callable([$this->query, 'offset']) || !is_callable([$this->query, 'limit'])) {
            throw new \LogicException('Pagination requires an array or a query supporting offset() and limit().');
        }
        $rows = [];
        foreach ($this->query->offset($offset)->limit($this->limit) as $row) {
            if (count($rows) >= $this->maxRows) {
                throw new UserError('Page row limit exceeded');
            }
            $rows[] = $row;
            if (count($rows) === $this->limit) {
                break;
            }
        }
        return $this->rows = $rows;
    }

    public function total(): int
    {
        return $this->count ??= count($this->query);
    }

    public function page(): int
    {
        return $this->page;
    }

    public function perPage(): int
    {
        return $this->limit;
    }

    public function lastPage(): int
    {
        return (int) ceil($this->total() / $this->limit);
    }

    public function hasMore(): bool
    {
        return $this->page < $this->lastPage();
    }
}
