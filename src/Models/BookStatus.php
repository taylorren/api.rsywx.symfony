<?php

namespace App\Models;

use App\Database\Connection;
use App\Database\Statement;
use App\Cache\ApcuCache;
use App\Support\Cached;
use App\Support\Row;
use PDO;

class BookStatus
{
    protected PDO $db;
    protected ApcuCache $cache;
    protected string $cacheKey = 'book_collection_status';
    protected int $cacheTtl = 86400; // 24 hours

    public function __construct()
    {
        $this->db = Connection::getInstance()->getConnection();
        $this->cache = new ApcuCache();
    }

    /**
     * @return array{data: array{total_books: int, total_pages: int, total_kwords: int, total_visits: int}, from_cache: bool}
     */
    public function getCollectionStatus(bool $forceRefresh = false): array
    {
        // The static totals (books/pages/keywords) change rarely and are cached
        // for 24h. total_visits changes constantly, so it is computed fresh on
        // every call from the denormalized counter column (a cheap SUM over the
        // ~2k-row book_book table) instead of being served stale from cache.
        $cached = $forceRefresh ? null : Cached::record($this->cache->get($this->cacheKey));
        $fromCache = ($cached !== null);

        if ($cached === null) {
            $cached = $this->fetchStaticStatsFromDb();
            $this->cache->set($this->cacheKey, $cached, $this->cacheTtl);
        }

        return [
            'data' => [
                'total_books' => Row::int($cached, 'total_books'),
                'total_pages' => Row::int($cached, 'total_pages'),
                'total_kwords' => Row::int($cached, 'total_kwords'),
                'total_visits' => $this->fetchTotalVisitsFromDb(),
            ],
            'from_cache' => $fromCache,
        ];
    }

    public function clearCache(): bool
    {
        return $this->cache->delete($this->cacheKey);
    }

    /**
     * @return array{total_books: int, total_pages: int, total_kwords: int}
     */
    private function fetchStaticStatsFromDb(): array
    {
        // Single aggregate pass over the small, fully indexed book_book table.
        $query = "
            SELECT
                COUNT(*)                AS total_books,
                COALESCE(SUM(page), 0)  AS total_pages,
                COALESCE(SUM(kword), 0) AS total_kwords
            FROM book_book
            WHERE location NOT IN ('na', '--')
        ";

        $row = Statement::fetchRow(Statement::query($this->db, $query));

        return [
            'total_books' => Row::int($row, 'total_books'),
            'total_pages' => Row::int($row, 'total_pages'),
            'total_kwords' => Row::int($row, 'total_kwords'),
        ];
    }

    private function fetchTotalVisitsFromDb(): int
    {
        // Reads the denormalized counter (maintained by the book_visit trigger)
        // instead of scanning the multi-million-row book_visit table.
        $query = "
            SELECT COALESCE(SUM(total_visits), 0) AS total_visits
            FROM book_book
            WHERE location NOT IN ('na', '--')
        ";

        return Row::int(Statement::fetchRow(Statement::query($this->db, $query)), 'total_visits');
    }
}
