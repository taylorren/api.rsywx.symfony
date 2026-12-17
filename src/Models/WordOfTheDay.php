<?php

namespace App\Models;

use App\Database\Connection;
use App\Database\Statement;
use PDO;
use App\Cache\ApcuCache;
use App\Exceptions\NotFoundException;
use App\Support\Row;

class WordOfTheDay
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Connection::getInstance()->getConnection();
    }

    /**
     * @return array{data: array{id: int, word: string, meaning: string, sentence: string, type: string}, from_cache: bool}
     */
    public function getWordOfTheDay(): array
    {
        // Always fetch a fresh random word - no caching needed for random data
        $wordData = $this->fetchWordOfTheDayFromDb();

        return [
            'data' => $wordData,
            'from_cache' => false // Never cached since it's always random
        ];
    }

    /**
     * @return array{id: int, word: string, meaning: string, sentence: string, type: string}
     */
    private function fetchWordOfTheDayFromDb(): array
    {
        // Random row by offset (avoids ORDER BY RAND()).
        $count = Row::int(Statement::fetchRow(Statement::query($this->db, "SELECT COUNT(*) AS c FROM wotd")), 'c');
        if ($count === 0) {
            throw new NotFoundException('No word available');
        }

        $stmt = Statement::prepare($this->db, "SELECT id, word, meaning, sentence, type FROM wotd LIMIT 1 OFFSET ?");
        $stmt->bindValue(1, random_int(0, $count - 1), PDO::PARAM_INT);
        $stmt->execute();
        $word = Statement::fetchRow($stmt);

        if ($word === null) {
            throw new NotFoundException('No word available');
        }

        return [
            'id' => Row::int($word, 'id'),
            'word' => Row::string($word, 'word', '') ?? '',
            'meaning' => Row::string($word, 'meaning', '') ?? '',
            'sentence' => Row::string($word, 'sentence', '') ?? '',
            'type' => Row::string($word, 'type', '') ?? ''
        ];
    }
}
