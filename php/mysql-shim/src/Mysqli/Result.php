<?php

declare(strict_types=1);

namespace MysqlShim\Mysqli;

/**
 * The part of mysqli_result that applications use. Values are strings or null,
 * as mysqli returns them for statements that are not prepared.
 */
final class Result
{
    public const ASSOC = 1;
    public const NUM = 2;
    public const BOTH = 3;

    public int $num_rows;
    public int $field_count;
    private int $position = 0;

    /**
     * @param list<string>           $columns
     * @param list<list<string|null>> $rows
     */
    public function __construct(private array $columns, private array $rows)
    {
        $this->num_rows = count($rows);
        $this->field_count = count($columns);
    }

    /** @return array<string, string|null>|null */
    public function fetch_assoc(): ?array
    {
        return $this->fetch_array(self::ASSOC);
    }

    /** @return list<string|null>|null */
    public function fetch_row(): ?array
    {
        return $this->fetch_array(self::NUM);
    }

    public function fetch_object(): ?\stdClass
    {
        $row = $this->fetch_array(self::ASSOC);

        return $row === null ? null : (object) $row;
    }

    /** @return array<int|string, string|null>|null */
    public function fetch_array(int $mode = self::BOTH): ?array
    {
        if (!isset($this->rows[$this->position])) {
            return null;
        }

        return $this->shape($this->rows[$this->position++], $mode);
    }

    /** @return list<array<int|string, string|null>> */
    public function fetch_all(int $mode = self::NUM): array
    {
        $all = [];
        while (($row = $this->fetch_array($mode)) !== null) {
            $all[] = $row;
        }

        return $all;
    }

    public function data_seek(int $offset): bool
    {
        if ($offset < 0 || $offset >= $this->num_rows) {
            return false;
        }
        $this->position = $offset;

        return true;
    }

    public function close(): void
    {
        $this->rows = [];
        $this->num_rows = 0;
        $this->position = 0;
    }

    public function free(): void
    {
        $this->close();
    }

    public function free_result(): void
    {
        $this->close();
    }

    /**
     * @param list<string|null> $row
     *
     * @return array<int|string, string|null>
     */
    private function shape(array $row, int $mode): array
    {
        if ($mode === self::NUM) {
            return $row;
        }
        $shaped = [];
        foreach ($row as $i => $value) {
            if ($mode === self::BOTH) {
                $shaped[$i] = $value;
            }
            $shaped[$this->columns[$i]] = $value;
        }

        return $shaped;
    }
}
