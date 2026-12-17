<?php

namespace App\Models;

use App\Database\Connection;
use App\Database\Statement;
use PDO;
use App\Exceptions\NotFoundException;
use App\Support\Row;

class QuoteOfTheDay
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Connection::getInstance()->getConnection();
    }

    /**
     * @return array{data: array{id: int, quote: string, source: string}, from_cache: bool}
     */
    public function getQuoteOfTheDay(): array
    {
        // Always fetch a fresh random quote - no caching needed for random data
        $quoteData = $this->fetchQuoteOfTheDayFromDb();

        return [
            'data' => $quoteData,
            'from_cache' => false // Never cached since it's always random
        ];
    }

    /**
     * @return array{id: int, quote: string, source: string}
     */
    private function fetchQuoteOfTheDayFromDb(): array
    {
        // Random row by offset (avoids ORDER BY RAND()).
        $count = Row::int(Statement::fetchRow(Statement::query($this->db, "SELECT COUNT(*) AS c FROM qotd")), 'c');
        if ($count === 0) {
            throw new NotFoundException('No quote available');
        }

        $stmt = Statement::prepare($this->db, "SELECT id, quote, source FROM qotd LIMIT 1 OFFSET ?");
        $stmt->bindValue(1, random_int(0, $count - 1), PDO::PARAM_INT);
        $stmt->execute();
        $quote = Statement::fetchRow($stmt);

        if ($quote === null) {
            throw new NotFoundException('No quote available');
        }

        return [
            'id' => Row::int($quote, 'id'),
            'quote' => Row::string($quote, 'quote', '') ?? '',
            'source' => Row::string($quote, 'source', '') ?? ''
        ];
    }
}