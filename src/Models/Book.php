<?php

namespace App\Models;

use App\Database\Connection;
use App\Exceptions\NotFoundException;
use App\Cache\ApcuCache;
use App\Config\Config;
use App\Database\Statement;
use App\Support\Cast;
use App\Support\Cached;
use App\Support\ClientIp;
use App\Support\Row;
use PDO;

class Book
{
    private PDO $db;
    private ApcuCache $cache;
    private int $cacheTtl = 86400; // 24 hours

    public function __construct()
    {
        $this->db = Connection::getInstance()->getConnection();
        $this->cache = new ApcuCache();
    }

    /**
     * @return array{data: array<string, mixed>, from_cache: bool}|null
     */
    public function getBookDetail(string $bookid, bool $forceRefresh = false, bool $recordVisit = true): ?array
    {
        $cacheKey = "book_detail_{$bookid}";

        $cachedBook = $forceRefresh ? null : Cached::record($this->cache->get($cacheKey));
        $fromCache = ($cachedBook !== null);

        // If not cached, fetch from database
        $bookData = $cachedBook ?? $this->fetchBookDataFromDb($bookid);

        if ($bookData === null) {
            return null; // Book not found
        }

        if ($cachedBook === null) {
            // Cache the book data
            $this->cache->set($cacheKey, $bookData, $this->cacheTtl);
        }

        $bookId = Row::int($bookData, 'id');

        // Always get fresh visit data
        $visitData = $this->getBookVisitData($bookId);

        // Update visit record when book is accessed (unless suppressed by the
        // caller, e.g. for prefetches / hover preloads -> ?visit=false).
        if ($recordVisit) {
            $this->updateVisit($bookId);
        }

        // Merge cached book data with fresh visit data
        return [
            'data' => array_merge($bookData, $visitData),
            'from_cache' => $fromCache
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchBookDataFromDb(string $bookid): ?array
    {
        // Get complete book information with all related data - FULL COVERAGE
        $query = "
            SELECT b.id, b.bookid, b.title, b.author, b.region, b.copyrighter, 
                   b.translated, b.purchdate, b.price, b.pubdate, b.printdate,
                   b.ver, b.deco, b.kword, b.page, b.isbn, b.category, 
                   b.ol, b.intro, b.instock, b.location,
                   p.name as place_name, 
                   pub.name as publisher_name
            FROM book_book b
            LEFT JOIN book_place p ON b.place = p.id
            LEFT JOIN book_publisher pub ON b.publisher = pub.id
            WHERE b.bookid = ? AND b.location NOT IN ('na', '--')
        ";

        $stmt = Statement::prepare($this->db, $query);
        $stmt->execute([$bookid]);
        $book = Statement::fetchRow($stmt);

        if (!$book) {
            return null;
        }

        // Get tags for this book
        $book['tags'] = $this->getBookTags(Row::int($book, 'id'));

        // Get reviews for this book
        $book['reviews'] = $this->getBookReviews(Row::int($book, 'id'));

        // Add generated cover URI
        $book['cover_uri'] = Config::coverUri(Row::string($book, 'bookid', '') ?? '');

        // Convert fields to proper types for complete coverage
        $book['id'] = Row::int($book, 'id');
        $book['translated'] = Row::bool($book, 'translated');
        $book['instock'] = Row::bool($book, 'instock');

        // Numeric fields with null handling
        $book['price'] = Cast::float(Row::raw($book, 'price'));
        $book['kword'] = Cast::int(Row::raw($book, 'kword'));
        $book['page'] = Cast::int(Row::raw($book, 'page'));

        // String fields with null handling (ensure consistent null values)
        $book['copyrighter'] = $book['copyrighter'] ?: null;
        $book['category'] = $book['category'] ?: null;
        $book['ol'] = $book['ol'] ?: null;
        $book['intro'] = $book['intro'] ?: null;
        $book['ver'] = $book['ver'] ?: null;
        $book['deco'] = $book['deco'] ?: null;

        return $book;
    }

    /**
     * @return list<string>
     */
    private function getBookTags(int $bookId): array
    {
        $query = "SELECT tag FROM book_taglist WHERE bid = ? ORDER BY tag";
        $stmt = Statement::prepare($this->db, $query);
        $stmt->execute([$bookId]);

        $tags = [];
        foreach (Statement::each($stmt) as $row) {
            $tags[] = Row::string($row, 'tag', '') ?? '';
        }

        return $tags;
    }

    /**
     * Batch-load tags for many books in one query.
     *
     * @param array<int, mixed> $bookIds
     * @return array<int, list<string>> map of book id => tag list
     */
    private function getTagsForBooks(array $bookIds): array
    {
        $bookIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => Cast::int($id) ?? 0, $bookIds)
        )));
        if (empty($bookIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));
        $query = "SELECT bid, tag FROM book_taglist WHERE bid IN ($placeholders) ORDER BY bid, tag";
        $stmt = Statement::prepare($this->db, $query);
        $stmt->execute($bookIds);

        $map = [];
        foreach (Statement::each($stmt) as $row) {
            $map[Row::int($row, 'bid')][] = Row::string($row, 'tag', '') ?? '';
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getBookReviews(int $bookId): array
    {
        $query = "
            SELECT r.id, r.title, r.datein, r.uri, r.feature
            FROM book_review r
            INNER JOIN book_headline h ON r.hid = h.hid
            WHERE h.bid = ? AND h.display = 1
            ORDER BY r.datein DESC
        ";

        $stmt = Statement::prepare($this->db, $query);
        $stmt->execute([$bookId]);

        return Statement::fetchAll($stmt);
    }

    /**
     * @return array{total_visits: int, last_visited: mixed}
     */
    private function getBookVisitData(int $bookId): array
    {
        // total_visits and last_visit are denormalized onto book_book (both
        // bumped by the book_visit INSERT trigger), so read them straight off
        // the row instead of aggregating book_visit per book.
        $query = "
            SELECT 
                total_visits,
                last_visit
            FROM book_book 
            WHERE id = ?
        ";

        $stmt = Statement::prepare($this->db, $query);
        $stmt->execute([$bookId]);
        $result = Statement::fetchRow($stmt);

        return [
            'total_visits' => Row::int($result, 'total_visits'),
            'last_visited' => Row::raw($result, 'last_visit')
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, from_cache: bool}
     */
    public function getLatestBooks(int $count = 1, bool $forceRefresh = false): array
    {
        $cacheKey = "latest_books_{$count}";

        // Get cached data
        $cachedBooks = $forceRefresh ? null : $this->cache->get($cacheKey);
        $booksData = Cached::rows($cachedBooks);
        $fromCache = ($cachedBooks !== null);

        // If not cached, fetch from database using new unified system
        if ($cachedBooks === null) {
            $queryBuilder = new BookQueryBuilder();
            $books = $queryBuilder
                ->includeFields(['purchase'])
                ->latest($count)
                ->execute();

            // Convert to array format for caching
            $booksData = array_map(function ($book) {
                return $book->toArray();
            }, $books);

            // Cache the result
            $this->cache->set($cacheKey, $booksData, $this->cacheTtl);
        }

        return [
            'data' => $booksData,
            'from_cache' => $fromCache
        ];
    }

    public function clearBookCache(string $bookid): bool
    {
        $cacheKey = "book_detail_{$bookid}";
        return $this->cache->delete($cacheKey);
    }

    public function clearLatestBooksCache(?int $count = null): bool
    {
        if ($count !== null) {
            $cacheKey = "latest_books_{$count}";
            return $this->cache->delete($cacheKey);
        }

        // For Symfony Cache, we can't easily iterate over keys, so clear all cache
        return $this->cache->clear();
    }

    /**
     * @return array{data: list<array<string, mixed>>, from_cache: bool}
     */
    public function getRandomBooks(int $count = 1, bool $forceRefresh = false): array
    {
        $cacheKey = "random_books_{$count}";

        // Random books shouldn't be cached for too long, use shorter TTL
        $randomCacheTtl = 3600; // 1 hour

        // Get cached data
        $cachedBooks = $forceRefresh ? null : $this->cache->get($cacheKey);
        $booksData = Cached::rows($cachedBooks);
        $fromCache = ($cachedBooks !== null);

        if ($cachedBooks === null) {
            $queryBuilder = new BookQueryBuilder();
            $queryBuilder->includeFields(['purchase', 'visit_stats']);

            // True random sample: ORDER BY RAND(). The book table is small
            // (~2k rows) so a full random sort is cheap. The previous random-offset
            // approach returned a *consecutive* run of ids (e.g. 01594..01599),
            // which is not random.
            $books = $queryBuilder
                ->orderBy('RAND()')
                ->limitTo($count)
                ->execute();

            // Convert to array format for caching
            $booksData = array_map(function ($book) {
                return $book->toArray();
            }, $books);

            // Cache the result with shorter TTL
            $this->cache->set($cacheKey, $booksData, $randomCacheTtl);
        }

        return [
            'data' => $booksData,
            'from_cache' => $fromCache
        ];
    }

    public function clearRandomBooksCache(?int $count = null): bool
    {
        if ($count !== null) {
            $cacheKey = "random_books_{$count}";
            return $this->cache->delete($cacheKey);
        }

        // For Symfony Cache, we can't easily iterate over keys, so clear all cache
        return $this->cache->clear();
    }

    /**
     * @return array{data: list<array<string, mixed>>, from_cache: bool}
     */
    public function getLastVisitedBooks(int $count = 1, bool $forceRefresh = false): array
    {
        $cacheKey = "last_visited_books_{$count}";

        // Get cached data
        $cachedBooks = $forceRefresh ? null : $this->cache->get($cacheKey);
        $booksData = Cached::rows($cachedBooks);
        $fromCache = ($cachedBooks !== null);

        // If not cached, fetch from database using unified system
        if ($cachedBooks === null) {
            $queryBuilder = new BookQueryBuilder();
            $books = $queryBuilder
                ->lastVisited($count)
                ->execute();

            // Convert to array format for caching
            $booksData = array_map(function ($book) {
                return $book->toArray();
            }, $books);

            // The list query is a 50-row backward index scan (~50 ms), so this
            // cache only absorbs bursts. Keep it very short: a visit that just
            // happened should appear in 最近阅览 on the next page load.
            $lastVisitedCacheTtl = 15; // seconds
            $this->cache->set($cacheKey, $booksData, $lastVisitedCacheTtl);
        }

        return [
            'data' => $booksData,
            'from_cache' => $fromCache
        ];
    }

    public function clearLastVisitedBooksCache(?int $count = null): bool
    {
        if ($count !== null) {
            $cacheKey = "last_visited_books_{$count}";
            return $this->cache->delete($cacheKey);
        }

        // For Symfony Cache, we can't easily iterate over keys, so clear all cache
        return $this->cache->clear();
    }

    /**
     * @return array{data: list<array<string, mixed>>, from_cache: bool}
     */
    public function getForgottenBooks(int $count = 1, bool $forceRefresh = false): array
    {
        $cacheKey = "forgotten_books_{$count}";

        // Forgotten books can have longer cache time (1 hour) since they change slowly
        $forgottenCacheTtl = 3600; // 1 hour

        // Get cached data
        $cachedBooks = $forceRefresh ? null : $this->cache->get($cacheKey);
        $booksData = Cached::rows($cachedBooks);
        $fromCache = ($cachedBooks !== null);

        // If not cached, fetch from database using unified system
        if ($cachedBooks === null) {
            $queryBuilder = new BookQueryBuilder();
            // forgotten() now uses the denormalized b.last_visit column and
            // produces all the required fields (last_visited, days_since_visit,
            // total_visits), so no extra field groups are needed.
            $books = $queryBuilder
                ->forgotten($count)
                ->execute();

            // Convert to array format for caching
            $booksData = array_map(function ($book) {
                return $book->toArray();
            }, $books);

            // Cache the result with longer TTL
            $this->cache->set($cacheKey, $booksData, $forgottenCacheTtl);
        }

        return [
            'data' => $booksData,
            'from_cache' => $fromCache
        ];
    }
    // DONE: book_book.last_visit now captures each book's latest visit date as a
    // denormalized redundancy, so /books/forgotten no longer computes
    // MAX(visitwhen) per book. It is maintained by a DB trigger that fires when
    // a new row is inserted into book_visit.

    public function clearForgottenBooksCache(?int $count = null): bool
    {
        if ($count !== null) {
            $cacheKey = "forgotten_books_{$count}";
            return $this->cache->delete($cacheKey);
        }

        // For Symfony Cache, we can't easily iterate over keys, so clear all cache
        return $this->cache->clear();
    }

    /**
     * @return array{data: list<array<string, mixed>>, from_cache: bool, date_info: array{requested_date: string, month_day: string, is_today: bool}}
     */
    public function getTodaysBooks(?int $month = null, ?int $date = null, bool $forceRefresh = false): array
    {
        // Default to today's date if not provided
        $month = $month ?? (int)date('n');
        $date = $date ?? (int)date('j');
        $currentYear = date('Y');

        // Format month and date with leading zeros for consistency
        $monthDay = sprintf('%02d-%02d', $month, $date);
        $requestedDate = sprintf('%04d-%02d-%02d', $currentYear, $month, $date);
        $todayMonthDay = date('m-d');
        $isToday = ($monthDay === $todayMonthDay);

        $cacheKey = "todays_books_{$monthDay}";

        // Today's books can be cached for a full day since they only change once per day
        $todaysCacheTtl = 86400; // 24 hours

        // Get cached data
        $cachedBooks = $forceRefresh ? null : $this->cache->get($cacheKey);
        $booksData = Cached::rows($cachedBooks);
        $fromCache = ($cachedBooks !== null);

        // If not cached, fetch from database using unified system
        if ($cachedBooks === null) {
            $queryBuilder = new BookQueryBuilder();
            $books = $queryBuilder
                ->includeFields(['purchase'])
                ->todaysBooks($month, $date)
                ->execute();

            // Convert to array format for caching
            $booksData = array_map(function ($book) {
                return $book->toArray();
            }, $books);

            // Cache the result with full day TTL
            $this->cache->set($cacheKey, $booksData, $todaysCacheTtl);
        }

        return [
            'data' => $booksData,
            'from_cache' => $fromCache,
            'date_info' => [
                'requested_date' => $requestedDate,
                'month_day' => $monthDay,
                'is_today' => $isToday
            ]
        ];
    }

    public function clearTodaysBooksCache(): bool
    {
        $monthDay = date('m-d');
        $cacheKey = "todays_books_{$monthDay}";
        return $this->cache->delete($cacheKey);
    }

    /**
     * @return array{data: array<mixed>, from_cache: bool, period_info: array<mixed>}
     */
    public function getVisitHistory(int $days = 30, bool $forceRefresh = false): array
    {
        $cacheKey = "visit_history_{$days}";

        // Range-indexed aggregation (~0.1 s after the range rewrite), so a
        // short TTL is enough: today's and the last-7-day figures should reflect
        // a visit within a minute or two instead of lagging an hour.
        $visitHistoryCacheTtl = 120; // 2 minutes

        // Get cached data
        $cachedHistory = $forceRefresh ? null : $this->cache->get($cacheKey);
        $fromCache = ($cachedHistory !== null);

        // If not cached, fetch from database
        if (is_array($cachedHistory)) {
            $dailyCounts = is_array($cachedHistory['daily_counts'] ?? null) ? $cachedHistory['daily_counts'] : [];
            $periodInfo = is_array($cachedHistory['period_info'] ?? null) ? $cachedHistory['period_info'] : [];
        } else {
            $historyData = $this->fetchVisitHistoryFromDb($days);
            $dailyCounts = $historyData['daily_counts'];
            $periodInfo = $historyData['period_info'];

            // Cache the result
            $this->cache->set($cacheKey, $historyData, $visitHistoryCacheTtl);
        }

        return [
            'data' => $dailyCounts,
            'from_cache' => $fromCache,
            'period_info' => $periodInfo
        ];
    }

    /**
     * @return array{daily_counts: list<array{date: string, visit_count: int, day_of_week: string}>, period_info: array{start_date: string, end_date: string, total_days: int, total_visits: int}}
     */
    private function fetchVisitHistoryFromDb(int $days): array
    {
        $now = new \DateTimeImmutable();
        $endDate = $now->format('Y-m-d');
        $startDate = $now->modify("-{$days} days")->format('Y-m-d');
        // Exclusive upper bound so the whole of $endDate is included.
        $endExclusive = $now->modify('+1 day')->format('Y-m-d');

        // Compare the bare column against range bounds: wrapping it in DATE()
        // makes the predicate non-sargable, so MySQL cannot seek and falls back
        // to a full scan of idx_book_visit_visitwhen (~3M entries, growing with
        // the archive rather than with $days). DATE() survives only in the
        // projection, which runs on the already-filtered rows.
        $query = "
            SELECT 
                DATE(visitwhen) as visit_date,
                COUNT(*) as visit_count
            FROM book_visit
            WHERE visitwhen >= ?
              AND visitwhen < ?
            GROUP BY visit_date
            ORDER BY visit_date ASC
        ";

        $stmt = Statement::prepare($this->db, $query);
        $stmt->execute([$startDate . ' 00:00:00', $endExclusive . ' 00:00:00']);
        $results = Statement::fetchAll($stmt);

        // Create a complete date range with zero counts for missing days
        $dailyCounts = [];
        $totalVisits = 0;
        $currentDate = new \DateTime($startDate);
        $endDateTime = new \DateTime($endDate);

        // Create array indexed by date for quick lookup.
        // NOTE: the grouping SQL above only selects visit_date and visit_count.
        // day_of_week is NOT available on the row, so it is computed from the
        // date in PHP below. Reading $row['day_of_week'] here would raise an
        // "Undefined array key" warning each request; under nginx + PHP-FPM
        // that stray output can be parsed as part of the response header block
        // and cause an "upstream sent too big header" error.
        $visitsByDate = [];
        foreach ($results as $row) {
            $visitCount = Row::int($row, 'visit_count');
            $visitsByDate[Row::string($row, 'visit_date', '') ?? ''] = $visitCount;
            $totalVisits += $visitCount;
        }

        // Fill in all dates in the range
        while ($currentDate <= $endDateTime) {
            $dateStr = $currentDate->format('Y-m-d');
            $dayOfWeek = $currentDate->format('l'); // Full day name

            $dailyCounts[] = [
                'date' => $dateStr,
                'visit_count' => $visitsByDate[$dateStr] ?? 0,
                'day_of_week' => $dayOfWeek
            ];

            $currentDate->add(new \DateInterval('P1D'));
        }

        return [
            'daily_counts' => $dailyCounts,
            'period_info' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'total_days' => $days + 1, // Include both start and end dates
                'total_visits' => $totalVisits
            ]
        ];
    }

    public function clearVisitHistoryCache(?int $days = null): bool
    {
        if ($days !== null) {
            $cacheKey = "visit_history_{$days}";
            return $this->cache->delete($cacheKey);
        }

        // Clear all visit history cache entries (this is a simplified approach)
        return $this->cache->clear();
    }

    /**
     * @return array{data: list<array<string, mixed>>, pagination: array{current_page: int, total_pages: int, total_results: int, per_page: int}}
     */
    public function listBooks(string $type = 'title', string $value = '-', int $page = 1, ?int $perPage = null): array
    {
        if ($perPage === null) {
            $perPage = Cast::int(Config::get('LIST_PER_PAGE')) ?? 10;
        }

        $queryBuilder = new BookQueryBuilder();
        $queryBuilder->includeFields(['purchase', 'rich']);

        // Always order by ID desc (latest books first)
        $queryBuilder->orderBy('b.id DESC');

        // Apply search filter if value is not a wildcard
        if ($value !== '-') {
            switch ($type) {
                case 'author':
                    $queryBuilder->searchByAuthor($value);
                    break;
                case 'title':
                    $queryBuilder->searchByTitle($value);
                    break;
                case 'tags':
                    $queryBuilder->searchByTag($value);
                    break;
                case 'misc':
                    $queryBuilder->searchMisc($value);
                    break;
            }
        }

        $result = $queryBuilder->paginate($page, $perPage)->execute();
        $total = $queryBuilder->count();

        // Load tags for all books in a single query (avoids an N+1 per row).
        $tagsByBook = $this->getTagsForBooks(array_map(static function ($book) {
            return Cast::int($book->id) ?? 0;
        }, $result));
        foreach ($result as $book) {
            $book->tags = $tagsByBook[Cast::int($book->id) ?? 0] ?? [];
        }

        $books = array_map(function ($book) {
            return $book->toArray();
        }, $result);

        return [
            'data' => $books,
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
                'total_results' => $total,
                'per_page' => $perPage
            ]
        ];
    }

    private function updateVisit(int $bookId): void
    {
        // Get client IP address
        $ipAddress = $this->getClientIpAddress();

        // Get geolocation data for the IP
        $geoData = $this->getIpGeolocation($ipAddress);

        $query = "
            INSERT INTO book_visit (bookid, visitwhen, ip_address, country, city, region)
            VALUES (?, NOW(), ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
            visitwhen = NOW(),
            ip_address = VALUES(ip_address),
            country = VALUES(country),
            city = VALUES(city),
            region = VALUES(region)
        ";

        $stmt = $this->db->prepare($query);
        $stmt->execute([
            $bookId,
            $ipAddress,
            $geoData['country'],
            $geoData['city'],
            $geoData['region']
        ]);
    }

    private function getClientIpAddress(): ?string
    {
        // Forwarding headers (X-Forwarded-For, X-Real-IP, CF-Connecting-IP, ...)
        // are only trusted when the immediate peer (REMOTE_ADDR) is a configured
        // proxy (TRUSTED_PROXIES); otherwise a client could spoof its address.
        return ClientIp::resolve($_SERVER, Config::trustedProxies());
    }

    /**
     * @return array{country: string|null, city: string|null, region: string|null}
     */
    private function getIpGeolocation(?string $ipAddress): array
    {
        // Default values
        $defaultGeo = [
            'country' => null,
            'city' => null,
            'region' => null
        ];

        // Geolocation is optional (privacy / latency): disable with
        // GEOLOCATION_ENABLED=false to skip the external lookup entirely.
        if (!Config::geolocationEnabled()) {
            return $defaultGeo;
        }

        // Skip geolocation for local/private IPs
        if (
            !$ipAddress ||
            filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
        ) {
            return $defaultGeo;
        }

        try {
            // Use ip-api.com (free service, 1000 requests/month limit).
            // The endpoint is configurable via GEOLOCATION_API_URL.
            $url = Config::geolocationApiUrl() . "/{$ipAddress}?fields=status,country,regionName,city";

            $context = stream_context_create([
                'http' => [
                    'timeout' => 3, // 3 second timeout
                    'user_agent' => 'RSYWX-Library-API/1.0'
                ]
            ]);

            $response = @file_get_contents($url, false, $context);

            if ($response === false) {
                return $defaultGeo;
            }

            $geo = Cached::record(json_decode($response, true));

            if (Row::string($geo, 'status') !== 'success') {
                return $defaultGeo;
            }

            return [
                'country' => Row::string($geo, 'country'),
                'city' => Row::string($geo, 'city'),
                'region' => Row::string($geo, 'regionName')
            ];
        } catch (\Exception $e) {
            // Log error if needed, but don't fail the visit tracking
            error_log("IP Geolocation failed for {$ipAddress}: " . $e->getMessage());
            return $defaultGeo;
        }
    }

    /**
     * @param list<string> $tags
     * @return array{added: list<string>, duplicates: list<string>}
     */
    public function addBookTags(string $bookid, array $tags): array
    {
        // First, get the book's internal ID
        $query = "SELECT id FROM book_book WHERE bookid = ? AND location NOT IN ('na', '--')";
        $stmt = Statement::prepare($this->db, $query);
        $stmt->execute([$bookid]);
        $book = Statement::fetchRow($stmt);

        if (!$book) {
            throw new NotFoundException('Book not found');
        }

        $bookId = Row::int($book, 'id');
        $addedTags = [];
        $duplicateTags = [];

        foreach ($tags as $tag) {
            $tag = trim($tag);
            if (empty($tag)) {
                continue;
            }

            // Check if tag already exists for this book
            $checkQuery = "SELECT COUNT(*) as count FROM book_taglist WHERE bid = ? AND tag = ?";
            $checkStmt = Statement::prepare($this->db, $checkQuery);
            $checkStmt->execute([$bookId, $tag]);
            $existing = Statement::fetchRow($checkStmt);
            $exists = Row::int($existing, 'count') > 0;

            if ($exists) {
                $duplicateTags[] = $tag;
            } else {
                // Insert new tag
                $insertQuery = "INSERT INTO book_taglist (bid, tag) VALUES (?, ?)";
                $insertStmt = Statement::prepare($this->db, $insertQuery);
                $insertStmt->execute([$bookId, $tag]);
                $addedTags[] = $tag;
            }
        }

        return [
            'added' => $addedTags,
            'duplicates' => $duplicateTags
        ];
    }

    /**
     * @return array{data: array<mixed>, categories: array<mixed>, discovery_info: array<mixed>, primary_factors: array<mixed>, from_cache: bool}|null
     */
    public function getRelatedBooks(string $bookid, int $count = 5, bool $forceRefresh = false): ?array
    {
        $cacheKey = "related_books_discovery_{$bookid}_{$count}";

        // Related books cache for 1 hour (they don't change frequently)
        $relatedCacheTtl = 3600;

        // Get cached data
        $cachedRelated = $forceRefresh ? null : $this->cache->get($cacheKey);
        $fromCache = ($cachedRelated !== null);

        $relatedData = $cachedRelated === null
            ? $this->computeDiscoveryRelatedBooks($bookid, $count)
            : Cached::record($cachedRelated);

        if ($relatedData === null) {
            return null; // Book not found
        }

        if ($cachedRelated === null) {
            // Cache the result
            $this->cache->set($cacheKey, $relatedData, $relatedCacheTtl);
        }

        return [
            'data' => is_array($relatedData['books'] ?? null) ? $relatedData['books'] : [],
            'categories' => is_array($relatedData['categories'] ?? null) ? $relatedData['categories'] : [],
            'discovery_info' => is_array($relatedData['discovery_info'] ?? null) ? $relatedData['discovery_info'] : [],
            'primary_factors' => is_array($relatedData['primary_factors'] ?? null) ? $relatedData['primary_factors'] : [],
            'from_cache' => $fromCache
        ];
    }

    /**
     * @return array{books: list<array<string, mixed>>, categories: array<string, int>, discovery_info: array<string, mixed>, primary_factors: array<int, string>}|null
     */
    private function computeDiscoveryRelatedBooks(string $bookid, int $count): ?array
    {
        // First, get the source book details
        $sourceBook = $this->fetchBookDataFromDb($bookid);
        if (!$sourceBook) {
            return null;
        }

        // Get expanded candidate pool for discovery
        $query = "
            SELECT b.id, b.bookid, b.title, b.author, b.region, b.category, 
                   b.copyrighter, b.translated, b.location, b.purchdate,
                   p.name as place_name, pub.name as publisher_name,
                   (SELECT COUNT(*) FROM book_visit bv WHERE bv.bookid = b.id) as visit_count
            FROM book_book b
            LEFT JOIN book_place p ON b.place = p.id
            LEFT JOIN book_publisher pub ON b.publisher = pub.id
            WHERE b.location NOT IN ('na', '--') 
              AND b.bookid != ?
            ORDER BY b.id DESC
            LIMIT 800
        ";

        $stmt = Statement::prepare($this->db, $query);
        $stmt->execute([$bookid]);
        $candidates = Statement::fetchAll($stmt);

        // Calculate discovery-enhanced scores
        $allScoredBooks = [];
        $primaryFactors = [];

        foreach ($candidates as $candidate) {
            $score = $this->calculateDiscoveryScore($sourceBook, $candidate);

            if ($score['total_score'] > 0.15) { // Lower threshold for discovery
                $candidate['tags'] = $this->getBookTags(Row::int($candidate, 'id'));
                $candidate['cover_uri'] = Config::coverUri(Row::string($candidate, 'bookid', '') ?? '');

                // Convert fields to proper types
                $candidate['id'] = Row::int($candidate, 'id');
                $candidate['translated'] = Row::bool($candidate, 'translated');
                $candidate['visit_count'] = Row::int($candidate, 'visit_count');

                $allScoredBooks[] = [
                    'book' => $candidate,
                    'similarity_score' => round($score['similarity_score'], 3),
                    'discovery_score' => round($score['discovery_score'], 3),
                    'total_score' => round($score['total_score'], 3),
                    'category' => $score['category'],
                    'relationship_reasons' => $score['reasons']
                ];

                // Track primary factors
                foreach ($score['factors'] as $factor) {
                    if (!in_array($factor, $primaryFactors)) {
                        $primaryFactors[] = $factor;
                    }
                }
            }
        }

        // Apply discovery distribution strategy
        return $this->applyDiscoveryDistribution($allScoredBooks, $count, $primaryFactors);
    }

    /**
     * @param array<string, mixed> $sourceBook
     * @param array<string, mixed> $candidateBook
     * @return array{similarity_score: float, discovery_score: float, total_score: float, category: string, reasons: list<string>, factors: array<int, string>}
     */
    private function calculateDiscoveryScore(array $sourceBook, array $candidateBook): array
    {
        // Get base similarity score
        $baseScore = $this->calculateSimilarityScore($sourceBook, $candidateBook);

        $similarityScore = $baseScore['total_score'];
        $discoveryScore = 0;
        $category = '相似推荐';
        $reasons = $baseScore['reasons'];
        $factors = $baseScore['factors'];

        // Get tags for discovery analysis
        $sourceAuthor = Row::string($sourceBook, 'author', '') ?? '';
        $candidateAuthor = Row::string($candidateBook, 'author', '') ?? '';
        $sourceRegion = Row::string($sourceBook, 'region', '') ?? '';
        $candidateRegion = Row::string($candidateBook, 'region', '') ?? '';

        $sourceTags = $this->getBookTags(Row::int($sourceBook, 'id'));
        $candidateTags = $this->getBookTags(Row::int($candidateBook, 'id'));

        // Discovery bonuses

        // 1. Different author but shared themes (exploration bonus)
        if (
            $sourceAuthor !== $candidateAuthor &&
            $sourceAuthor !== '佚名' && $candidateAuthor !== '佚名' &&
            $sourceAuthor !== 'anonymous' && $candidateAuthor !== 'anonymous'
        ) {
            $tagOverlap = count(array_intersect($sourceTags, $candidateTags));
            if ($tagOverlap >= 1 && $tagOverlap <= 2) {
                $discoveryScore += 0.15;
                $category = '探索作者';
                $reasons[] = "探索新作者: " . $candidateAuthor;
                $factors[] = 'author_exploration';
            }
        }

        // 2. Different region but similar themes (文化桥梁)
        if ($sourceRegion !== $candidateRegion) {
            $tagOverlap = count(array_intersect($sourceTags, $candidateTags));
            if ($tagOverlap >= 1) {
                $discoveryScore += 0.12;
                $category = '文化桥梁';
                $reasons[] = "文化桥梁: " . $candidateRegion;
                $factors[] = 'cultural_exploration';
            }
        }

        // 3. Adjacent genre discovery (expand literary horizons)
        $adjacentGenres = $this->findAdjacentGenres($sourceTags);
        $candidateGenreMatch = array_intersect($adjacentGenres, $candidateTags);
        if (!empty($candidateGenreMatch)) {
            $discoveryScore += 0.1;
            $category = '发现类型';
            $reasons[] = "相邻类型: " . implode(', ', array_slice($candidateGenreMatch, 0, 2));
            $factors[] = 'genre_expansion';
        }

        // 4. Quality/popularity bonus (ensure good discoveries)
        $visitCount = Row::int($candidateBook, 'visit_count');
        if ($visitCount > 100) { // Well-regarded books
            $discoveryScore += 0.05;
            $factors[] = 'quality_filter';
        }

        // 5. Serendipity factor for highly-rated books with minimal overlap
        if ($visitCount > 500 && $similarityScore < 0.2 && $similarityScore > 0.05) {
            $discoveryScore += 0.2;
            $category = '意外发现';
            $reasons[] = "意外发现: 高质量推荐";
            $factors[] = 'serendipity';
        }

        $totalScore = ($similarityScore * 0.7) + ($discoveryScore * 0.3);

        return [
            'similarity_score' => $similarityScore,
            'discovery_score' => $discoveryScore,
            'total_score' => $totalScore,
            'category' => $category,
            'reasons' => $reasons,
            'factors' => array_unique($factors)
        ];
    }

    /**
     * @param list<string> $sourceTags
     * @return array<int, string>
     */
    private function findAdjacentGenres(array $sourceTags): array
    {
        // Define genre adjacency map for literary discovery
        $genreMap = [
            '文学' => ['哲学', '历史', '传记', '散文', '诗歌'],
            '哲学' => ['文学', '宗教', '心理学', '社会学'],
            '历史' => ['传记', '政治', '文学', '社会学'],
            '科幻' => ['哲学', '科学', '未来学', '技术'],
            '推理' => ['心理学', '犯罪', '悬疑', '社会'],
            '经典' => ['文学', '哲学', '历史', '传记'],
            '现代' => ['当代', '实验', '先锋', '后现代'],
            '意大利' => ['欧洲', '地中海', '拉丁', '文艺复兴'],
            '散文' => ['随笔', '游记', '回忆录', '日记']
        ];

        $adjacentGenres = [];
        foreach ($sourceTags as $tag) {
            if (isset($genreMap[$tag])) {
                $adjacentGenres = array_merge($adjacentGenres, $genreMap[$tag]);
            }
        }

        return array_unique($adjacentGenres);
    }

    /**
     * @param array<int, array<string, mixed>> $allScoredBooks
     * @param array<int, string>              $primaryFactors
     * @return array{books: list<array<string, mixed>>, categories: array<string, int>, discovery_info: array<string, mixed>, primary_factors: array<int, string>}
     */
    private function applyDiscoveryDistribution(array $allScoredBooks, int $count, array $primaryFactors): array
    {
        // Sort by total score (discovery-enhanced)
        usort($allScoredBooks, function ($a, $b) {
            return $b['total_score'] <=> $a['total_score'];
        });

        // Apply discovery distribution strategy
        $distribution = $this->calculateDistribution($count);

        $categorizedBooks = [
            '相似推荐' => [],
            '探索作者' => [],
            '文化桥梁' => [],
            '发现类型' => [],
            '意外发现' => []
        ];

        // Group books by category
        foreach ($allScoredBooks as $book) {
            $category = Row::string($book, 'category', '') ?? '';
            if (isset($categorizedBooks[$category])) {
                $categorizedBooks[$category][] = $book;
            }
        }

        // Select books according to distribution
        $finalBooks = [];
        $categoryInfo = [];

        foreach ($distribution as $category => $targetCount) {
            if ($targetCount > 0 && !empty($categorizedBooks[$category])) {
                $selected = array_slice($categorizedBooks[$category], 0, $targetCount);
                $finalBooks = array_merge($finalBooks, $selected);
                $categoryInfo[$category] = count($selected);
            }
        }

        // Fill remaining slots with best available books
        $remaining = $count - count($finalBooks);
        if ($remaining > 0) {
            $usedIds = array_column($finalBooks, 'book');
            $usedIds = array_column($usedIds, 'id');

            foreach ($allScoredBooks as $book) {
                if ($remaining <= 0) break;
                if (!in_array(Row::int(Row::map($book, 'book'), 'id'), $usedIds)) {
                    $finalBooks[] = $book;
                    $remaining--;
                }
            }
        }

        // Sort final results by total score
        usort($finalBooks, function ($a, $b) {
            return $b['total_score'] <=> $a['total_score'];
        });

        return [
            'books' => array_slice($finalBooks, 0, $count),
            'categories' => $categoryInfo,
            'discovery_info' => [
                'distribution_strategy' => $distribution,
                'total_candidates' => count($allScoredBooks),
                'discovery_enabled' => true
            ],
            'primary_factors' => $primaryFactors
        ];
    }

    /**
     * @return array<string, int>
     */
    private function calculateDistribution(int $count): array
    {
        // Discovery distribution strategy based on count
        if ($count <= 3) {
            return [
                '相似推荐' => max(1, intval($count * 0.7)),
                '探索作者' => max(0, intval($count * 0.3)),
                '文化桥梁' => 0,
                '发现类型' => 0,
                '意外发现' => 0
            ];
        } elseif ($count <= 5) {
            return [
                '相似推荐' => max(2, intval($count * 0.6)),
                '探索作者' => max(1, intval($count * 0.25)),
                '文化桥梁' => max(0, intval($count * 0.1)),
                '发现类型' => max(0, intval($count * 0.05)),
                '意外发现' => 0
            ];
        } else {
            return [
                '相似推荐' => max(3, intval($count * 0.5)),
                '探索作者' => max(1, intval($count * 0.25)),
                '文化桥梁' => max(1, intval($count * 0.15)),
                '发现类型' => max(1, intval($count * 0.08)),
                '意外发现' => max(0, intval($count * 0.02))
            ];
        }
    }

    /**
     * @param array<string, mixed> $sourceBook
     * @param array<string, mixed> $candidateBook
     * @return array{total_score: float, reasons: list<string>, factors: array<int, string>}
     */
    private function calculateSimilarityScore(array $sourceBook, array $candidateBook): array
    {
        $score = 0;
        $reasons = [];
        $factors = [];

        // Get tags for both books
        $sourceTags = $this->getBookTags(Row::int($sourceBook, 'id'));
        $candidateTags = $this->getBookTags(Row::int($candidateBook, 'id'));

        // 1. Tag-based similarity (40% weight)
        $tagSimilarity = $this->calculateTagSimilarity($sourceTags, $candidateTags);
        if ($tagSimilarity > 0) {
            $score += $tagSimilarity * 0.4;
            $factors[] = 'tags';

            $commonTags = array_intersect($sourceTags, $candidateTags);
            if (!empty($commonTags)) {
                $reasons[] = "共同标签: " . implode(', ', array_slice($commonTags, 0, 3));
            }
        }

        $sourceAuthor = Row::string($sourceBook, 'author', '') ?? '';
        $candidateAuthor = Row::string($candidateBook, 'author', '') ?? '';
        $sourceRegion = Row::string($sourceBook, 'region', '') ?? '';
        $candidateRegion = Row::string($candidateBook, 'region', '') ?? '';
        $sourceCopyrighter = Row::string($sourceBook, 'copyrighter', '') ?? '';
        $candidateCopyrighter = Row::string($candidateBook, 'copyrighter', '') ?? '';
        $sourceCategory = Row::string($sourceBook, 'category', '') ?? '';
        $candidateCategory = Row::string($candidateBook, 'category', '') ?? '';

        // 2. Author relationship (25% weight)
        $authorScore = 0;
        if (
            $sourceAuthor === $candidateAuthor &&
            $sourceAuthor !== '佚名' && $sourceAuthor !== 'anonymous'
        ) {
            $authorScore = 1.0;
            $reasons[] = "同一作者: " . $sourceAuthor;
            $factors[] = 'author';
        } elseif ($sourceRegion === $candidateRegion && $sourceRegion !== '中国') {
            $authorScore = 0.3;
            $reasons[] = "同一地区: " . $sourceRegion;
            $factors[] = 'region';
        }

        if ($sourceCopyrighter !== '' && $sourceCopyrighter === $candidateCopyrighter) {
            $authorScore += 0.2;
            $reasons[] = "同一译者: " . $sourceCopyrighter;
            $factors[] = 'translator';
        }

        $score += min($authorScore, 1.0) * 0.25;

        // 3. Category similarity (20% weight)
        if ($sourceCategory !== '' && $candidateCategory !== '') {
            $categoryScore = $this->calculateCategorySimilarity($sourceCategory, $candidateCategory);
            if ($categoryScore > 0) {
                $score += $categoryScore * 0.2;
                $factors[] = 'category';
                if ($categoryScore > 0.8) {
                    $reasons[] = "相同分类: " . trim($sourceCategory);
                }
            }
        }

        // 4. Behavioral similarity (15% weight) - simplified for prototype
        $behavioralScore = 0;

        // Remove location-based scoring - too personal/physical

        // Purchase date proximity (within 1 year)
        $sourcePurchase = new \DateTime(Row::string($sourceBook, 'purchdate', 'now') ?? 'now');
        $candidatePurchase = new \DateTime(Row::string($candidateBook, 'purchdate', 'now') ?? 'now');
        $daysDiff = abs($sourcePurchase->diff($candidatePurchase)->days);

        if ($daysDiff <= 365) {
            $proximityScore = 1 - ($daysDiff / 365);
            $behavioralScore += $proximityScore * 0.4;
            if ($daysDiff <= 30) {
                $reasons[] = "相近购买时间";
                $factors[] = 'purchase_time';
            }
        }

        $score += min($behavioralScore, 1.0) * 0.15;

        return [
            'total_score' => min($score, 1.0),
            'reasons' => $reasons,
            'factors' => array_unique($factors)
        ];
    }

    /**
     * @param list<string> $tags1
     * @param list<string> $tags2
     */
    private function calculateTagSimilarity(array $tags1, array $tags2): float
    {
        if (empty($tags1) || empty($tags2)) {
            return 0;
        }

        $intersection = array_intersect($tags1, $tags2);
        $union = array_unique(array_merge($tags1, $tags2));

        // Jaccard similarity coefficient
        return count($intersection) / count($union);
    }

    private function calculateCategorySimilarity(string $cat1, string $cat2): float
    {
        $cat1 = trim($cat1);
        $cat2 = trim($cat2);

        if ($cat1 === $cat2) {
            return 1.0;
        }

        // Extract main category (before the dot)
        $main1 = explode('.', $cat1)[0];
        $main2 = explode('.', $cat2)[0];

        if ($main1 === $main2) {
            return 0.6;
        }

        return 0;
    }

    /**
     * @return array{data: list<array<string, mixed>>, from_cache: bool}
     */
    public function getMostPopularBooks(int $count = 1, bool $forceRefresh = false): array
    {
        $cacheKey = "most_popular_books_{$count}";

        // Get cached data
        $cachedBooks = $forceRefresh ? null : $this->cache->get($cacheKey);
        $booksData = Cached::rows($cachedBooks);
        $fromCache = ($cachedBooks !== null);

        // If not cached, fetch from database using unified system
        if ($cachedBooks === null) {
            $queryBuilder = new BookQueryBuilder();
            $books = $queryBuilder
                ->includeFields(['purchase', 'visit_stats'])
                ->mostPopular($count)
                ->execute();

            // Convert to array format for caching
            $booksData = array_map(function ($book) {
                return $book->toArray();
            }, $books);

            // Cache the result for 1 hour (popular books don't change frequently)
            $popularCacheTtl = 3600; // 1 hour
            $this->cache->set($cacheKey, $booksData, $popularCacheTtl);
        }

        return [
            'data' => $booksData,
            'from_cache' => $fromCache
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, from_cache: bool}
     */
    public function getMostUnpopularBooks(int $count = 1, bool $forceRefresh = false): array
    {
        $cacheKey = "most_unpopular_books_{$count}";

        // Get cached data
        $cachedBooks = $forceRefresh ? null : $this->cache->get($cacheKey);
        $booksData = Cached::rows($cachedBooks);
        $fromCache = ($cachedBooks !== null);

        // If not cached, fetch from database using unified system
        if ($cachedBooks === null) {
            $queryBuilder = new BookQueryBuilder();
            $books = $queryBuilder
                ->includeFields(['purchase', 'visit_stats'])
                ->leastPopular($count)
                ->execute();

            // Convert to array format for caching
            $booksData = array_map(function ($book) {
                return $book->toArray();
            }, $books);

            // Cache the result for 1 hour (unpopular books don't change frequently)
            $unpopularCacheTtl = 3600; // 1 hour
            $this->cache->set($cacheKey, $booksData, $unpopularCacheTtl);
        }

        return [
            'data' => $booksData,
            'from_cache' => $fromCache
        ];
    }
}
