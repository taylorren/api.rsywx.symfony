<?php

namespace App\Models;

use App\Database\Connection;
use App\Database\Statement;
use PDO;
use App\Cache\ApcuCache;
use App\Config\Config;
use App\Support\Cached;
use App\Support\Row;

class Reading
{
    private PDO $db;
    private ApcuCache $cache;

    public function __construct()
    {
        $this->db = Connection::getInstance()->getConnection();
        $this->cache = new ApcuCache();
    }

    /**
     * @return array{data: array{books_read: int, reviews_written: int, reading_period: array<string, mixed>}, from_cache: bool}
     */
    public function getReadingSummary(bool $forceRefresh = false): array
    {
        $cacheKey = "reading_summary";

        // Cache for 24 hours since reading stats don't change frequently
        $readingCacheTtl = 86400; // 24 hours

        // Get cached data
        $cached = $forceRefresh ? null : Cached::record($this->cache->get($cacheKey));
        $fromCache = ($cached !== null);

        // If not cached, fetch from database
        if ($cached === null) {
            $summaryData = $this->fetchReadingSummaryFromDb();

            // Cache the result
            $this->cache->set($cacheKey, $summaryData, $readingCacheTtl);
            $cached = $summaryData;
        }

        return [
            'data' => [
                'books_read' => Row::int($cached, 'books_read'),
                'reviews_written' => Row::int($cached, 'reviews_written'),
                'reading_period' => Row::map($cached, 'reading_period'),
            ],
            'from_cache' => $fromCache
        ];
    }

    /**
     * @return array{books_read: int, reviews_written: int, reading_period: array{earliest_date: string|null, latest_date: string|null, total_days: int}}
     */
    private function fetchReadingSummaryFromDb(): array
    {
        // Get books read count (headlines with display = 1)
        $booksReadQuery = "SELECT COUNT(bid) as books_read FROM book_headline WHERE display = 1";
        $stmt = Statement::prepare($this->db, $booksReadQuery);
        $stmt->execute();
        $booksRead = Row::int(Statement::fetchRow($stmt), 'books_read');

        // Get reviews written count (reviews linked to displayed headlines)
        $reviewsQuery = "
            SELECT COUNT(r.id) as reviews_written
            FROM book_review r 
            INNER JOIN book_headline h ON r.hid = h.hid 
            WHERE h.display = 1
        ";
        $stmt = Statement::prepare($this->db, $reviewsQuery);
        $stmt->execute();
        $reviewsWritten = Row::int(Statement::fetchRow($stmt), 'reviews_written');

        // Get reading period (date range from displayed headlines)
        $dateRangeQuery = "
            SELECT 
                MIN(create_at) as earliest_date,
                MAX(create_at) as latest_date
            FROM book_headline 
            WHERE display = 1
        ";
        $stmt = Statement::prepare($this->db, $dateRangeQuery);
        $stmt->execute();
        $dateRange = Statement::fetchRow($stmt);

        $earliestDate = Row::string($dateRange, 'earliest_date');
        $latestDate = Row::string($dateRange, 'latest_date');

        // Calculate total days between earliest and latest dates
        $totalDays = 0;
        if ($earliestDate !== null && $latestDate !== null) {
            $earliest = new \DateTime($earliestDate);
            $latest = new \DateTime($latestDate);
            $totalDays = $latest->diff($earliest)->days;
        }

        return [
            'books_read' => $booksRead,
            'reviews_written' => $reviewsWritten,
            'reading_period' => [
                'earliest_date' => $earliestDate,
                'latest_date' => $latestDate,
                'total_days' => $totalDays
            ]
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, from_cache: bool}
     */
    public function getLatestReadings(int $count = 1, bool $forceRefresh = false): array
    {
        $cacheKey = "latest_readings_{$count}";

        // Cache for 2 hours since reading activities don't change very frequently
        $latestReadingsCacheTtl = 7200; // 2 hours

        // Get cached data
        $cached = $forceRefresh ? null : $this->cache->get($cacheKey);
        $readingsData = Cached::rows($cached);
        $fromCache = ($cached !== null);

        // If not cached, fetch from database
        if ($cached === null) {
            $readingsData = $this->fetchLatestReadingsFromDb($count);

            // Cache the result
            $this->cache->set($cacheKey, $readingsData, $latestReadingsCacheTtl);
        }

        return [
            'data' => $readingsData,
            'from_cache' => $fromCache
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchLatestReadingsFromDb(int $count): array
    {
        $query = "
            SELECT r.title, r.datein, r.uri, r.feature,
                   b.bookid, b.title as book_title
            FROM book_review r
            INNER JOIN book_headline h ON r.hid = h.hid
            INNER JOIN book_book b ON h.bid = b.id
            WHERE h.display = 1
            ORDER BY r.datein DESC
            LIMIT ?
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute([$count]);
        $readings = Statement::fetchAll($stmt);

        // Add cover URI for the book being reviewed
        foreach ($readings as &$reading) {
            $reading['cover_uri'] = Config::coverUri(Row::string($reading, 'bookid', '') ?? '');
        }

        return $readings;
    }

    public function clearReadingSummaryCache(): bool
    {
        $cacheKey = "reading_summary";
        return $this->cache->delete($cacheKey);
    }

    public function clearLatestReadingsCache(?int $count = null): bool
    {
        if ($count !== null) {
            $cacheKey = "latest_readings_{$count}";
            return $this->cache->delete($cacheKey);
        }

        // For clearing all latest readings cache, we'd need to clear all cache
        return $this->cache->clear();
    }

    /**
     * @return array{data: list<array<string, mixed>>, pagination: array<string, mixed>, from_cache: bool}
     */
    public function getReviewsPaginated(int $page = 1, int $perPage = 9, bool $forceRefresh = false): array
    {
        $cacheKey = "reviews_paginated_{$page}_{$perPage}";

        // Cache for 1 hour since reviews don't change very frequently
        $reviewsCacheTtl = 3600; // 1 hour

        // Get cached data
        $cached = $forceRefresh ? null : Cached::record($this->cache->get($cacheKey));
        $fromCache = ($cached !== null);

        // If not cached, fetch from database
        if ($cached === null) {
            $cached = $this->fetchReviewsPaginatedFromDb($page, $perPage);

            // Cache the result
            $this->cache->set($cacheKey, $cached, $reviewsCacheTtl);
        }

        return [
            'data' => Cached::rows(Row::raw($cached, 'reviews')),
            'pagination' => Row::map($cached, 'pagination'),
            'from_cache' => $fromCache
        ];
    }

    /**
     * @return array{reviews: list<array<string, mixed>>, pagination: array<string, int>}
     */
    private function fetchReviewsPaginatedFromDb(int $page, int $perPage): array
    {
        // First, get total count for pagination
        $countQuery = "
            SELECT COUNT(r.id) as total_count
            FROM book_review r
            INNER JOIN book_headline h ON r.hid = h.hid
            WHERE h.display = 1
        ";

        $stmt = Statement::prepare($this->db, $countQuery);
        $stmt->execute();
        $totalCount = Row::int(Statement::fetchRow($stmt), 'total_count');

        // Calculate pagination info
        $totalPages = $perPage > 0 ? (int) ceil($totalCount / $perPage) : 0;
        $offset = ($page - 1) * $perPage;

        // Get the reviews for current page
        $reviewsQuery = "
            SELECT r.title, r.datein, r.uri, r.feature,
                   b.bookid, b.title as book_title
            FROM book_review r
            INNER JOIN book_headline h ON r.hid = h.hid
            INNER JOIN book_book b ON h.bid = b.id
            WHERE h.display = 1
            ORDER BY r.datein DESC
            LIMIT ? OFFSET ?
        ";

        $stmt = Statement::prepare($this->db, $reviewsQuery);
        $stmt->execute([$perPage, $offset]);
        $reviews = Statement::fetchAll($stmt);

        // Add cover URI for each book being reviewed
        foreach ($reviews as &$review) {
            $review['cover_uri'] = Config::coverUri(Row::string($review, 'bookid', '') ?? '');
        }

        return [
            'reviews' => $reviews,
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'total_results' => $totalCount,
                'per_page' => $perPage
            ]
        ];
    }

    public function clearReviewsPaginatedCache(?int $page = null, ?int $perPage = null): bool
    {
        if ($page !== null && $perPage !== null) {
            $cacheKey = "reviews_paginated_{$page}_{$perPage}";
            return $this->cache->delete($cacheKey);
        }

        // For clearing all paginated reviews cache, we'd need to clear all cache
        return $this->cache->clear();
    }
}
