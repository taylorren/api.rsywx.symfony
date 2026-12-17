<?php

namespace App\WordPress;

use App\Config\Config;
use App\Database\Statement;
use App\Support\Row;
use PDO;
use PDOException;

/**
 * Simple WordPress Database Client
 * Direct database access without interfaces, configs, or abstractions
 */
class SimpleWordPressDB
{
    private PDO $pdo;
    private string $prefix;

    public function __construct(string $host, string $dbname, string $username, string $password, string $prefix = 'wp_')
    {
        $this->prefix = $prefix;
        
        $dsn = "mysql:host={$host};dbname={$dbname};charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        try {
            $this->pdo = new PDO($dsn, $username, $password, $options);
        } catch (PDOException $e) {
            throw new \Exception("WordPress DB connection failed: " . $e->getMessage());
        }
    }

    /**
     * Get posts published on this day in history
     * Similar to the book API's "today's books" functionality
     */
    /**
     * @return list<array<string, mixed>>
     */
    public function getPostsOnThisDay(?int $month = null, ?int $day = null): array
    {
        // Use current date if not specified
        if ($month === null || $day === null) {
            $month = (int)date('n');
            $day = (int)date('j');
        }

        // Get posts from previous years on this exact day
        // Exclude post_content (too long) and add post_name for permalink
        $sql = "SELECT p.ID, p.post_title, p.post_name, p.post_excerpt, 
                       p.post_date, p.post_status, u.display_name as author,
                       YEAR(CURDATE()) - YEAR(p.post_date) as years_ago
                FROM {$this->prefix}posts p 
                LEFT JOIN {$this->prefix}users u ON p.post_author = u.ID 
                WHERE p.post_status = 'publish' 
                AND p.post_type = 'post'
                AND MONTH(p.post_date) = ?
                AND DAY(p.post_date) = ?
                AND YEAR(p.post_date) < YEAR(CURDATE())
                ORDER BY p.post_date DESC";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$month, $day]);
        $posts = Statement::fetchAll($stmt);
        
        // Add permalink to each post
        $blogUrl = Config::blogUrl();
        foreach ($posts as &$post) {
            // Generate WordPress permalink: https://blog.rsywx.net/YYYY/MM/DD/post-name/
            $post['permalink'] = self::buildPermalink($blogUrl, $post);
        }
        
        return $posts;
    }

    /**
     * Get the latest published posts (newest first).
     * Used by the frontend index page for its "latest posts" block.
     */
    /**
     * @return list<array<string, mixed>>
     */
    public function getLatestPosts(int $count = 3): array
    {
        $count = max(1, $count);

        // Include post_content so an excerpt can be derived when the
        // stored post_excerpt is empty; it is stripped before returning.
        $sql = "SELECT p.ID, p.post_title, p.post_name, p.post_excerpt,
                       p.post_content, p.post_date, p.post_status,
                       u.display_name as author
                FROM {$this->prefix}posts p
                LEFT JOIN {$this->prefix}users u ON p.post_author = u.ID
                WHERE p.post_status = 'publish'
                AND p.post_type = 'post'
                ORDER BY p.post_date DESC
                LIMIT ?";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$count]);
        $posts = Statement::fetchAll($stmt);

        $blogUrl = Config::blogUrl();
        foreach ($posts as &$post) {
            $post['post_excerpt'] = self::buildExcerpt(
                Row::string($post, 'post_excerpt'),
                Row::string($post, 'post_content')
            );
            unset($post['post_content']); // too long for a list response

            // Generate WordPress permalink: https://blog.rsywx.net/YYYY/MM/DD/post-name/
            $post['permalink'] = self::buildPermalink($blogUrl, $post);
        }

        return $posts;
    }

    /**
     * Build a WordPress permalink (https://blog/YYYY/MM/DD/post-name/) for a row.
     *
     * @param array<string, mixed> $post
     */
    private static function buildPermalink(string $blogUrl, array $post): string
    {
        $date = new \DateTime(Row::string($post, 'post_date', 'now') ?? 'now');

        return sprintf(
            '%s/%04d/%02d/%02d/%s/',
            rtrim($blogUrl, '/'),
            $date->format('Y'),
            $date->format('m'),
            $date->format('d'),
            Row::string($post, 'post_name', '') ?? ''
        );
    }

    /**
     * Build a plain-text excerpt: the stored excerpt wins when present,
     * otherwise fall back to the first 150 characters of the post content
     * with HTML stripped and whitespace collapsed.
     */
    public static function buildExcerpt(?string $excerpt, ?string $content, int $maxLength = 150): string
    {
        $excerpt = trim((string)$excerpt);
        if ($excerpt !== '') {
            return $excerpt;
        }

        $text = strip_tags((string)$content);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? '';
        $text = trim($text);

        if ($text === '' || mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $maxLength)) . '...';
    }

    /**
     * Raw query for custom needs
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function query(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return Statement::fetchAll($stmt);
    }
}