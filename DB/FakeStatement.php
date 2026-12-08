<?php
declare(strict_types=1);

namespace Storeframe\Cachepack\DB;

use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Storeframe\Cachepack\Model\Engine;

/**
 * A statement that serves stored rows (P3). Same type as the adapter's real statement. Rows are kept as numeric arrays
 * plus column names, so every fetch style is rebuilt the way PDO builds it (a later column with the same name wins in
 * ASSOC, as in PDO). A style it does not know re-runs the real statement and hands over to it.
 */
final class FakeStatement extends \Magento\Framework\DB\Statement\Pdo\Mysql
{
    private array $cols = [];
    private array $rows = [];
    private int $pos = 0;
    private string $sqlText = '';
    private array $bindVals = [];
    private $real = null;

    public static function make(Mysql $adapter, array $cols, array $rows, string $sql, array $bind): self
    {
        $s = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $s->_adapter = $adapter;
        $s->_fetchMode = $adapter->getFetchMode();
        $s->cols = $cols;
        $s->rows = $rows;
        $s->sqlText = $sql;
        $s->bindVals = $bind;
        return $s;
    }

    private function realStmt()
    {
        if ($this->real === null) {
            Engine::fakeFallback();
            $this->real = Engine::realQuery($this->_adapter, $this->sqlText, $this->bindVals);
            for ($i = 0; $i < $this->pos; $i++) {
                $this->real->fetch(\PDO::FETCH_NUM);
            }
        }
        return $this->real;
    }

    private function conv(array $r, int $style)
    {
        switch ($style) {
            case \PDO::FETCH_NUM:
                return $r;
            case \PDO::FETCH_ASSOC:
                $a = [];
                foreach ($this->cols as $i => $n) {
                    $a[$n] = $r[$i];
                }
                return $a;
            case \PDO::FETCH_BOTH:
                $a = [];
                foreach ($this->cols as $i => $n) {
                    $a[$n] = $r[$i];
                    $a[$i] = $r[$i];
                }
                return $a;
            case \PDO::FETCH_OBJ:
                $a = [];
                foreach ($this->cols as $i => $n) {
                    $a[$n] = $r[$i];
                }
                return (object)$a;
        }
        return null;
    }

    public function fetch($style = null, $cursor = null, $offset = null)
    {
        if ($this->real !== null) {
            return $this->real->fetch($style, $cursor, $offset);
        }
        $style = $style ?? $this->_fetchMode;
        if (!in_array($style, [\PDO::FETCH_NUM, \PDO::FETCH_ASSOC, \PDO::FETCH_BOTH, \PDO::FETCH_OBJ], true)
            || ($cursor !== null && $cursor !== \PDO::FETCH_ORI_NEXT)) {
            return $this->realStmt()->fetch($style, $cursor, $offset);
        }
        if ($this->pos >= count($this->rows)) {
            return false;
        }
        return $this->conv($this->rows[$this->pos++], $style);
    }

    public function fetchAll($style = null, $col = null)
    {
        if ($this->real !== null) {
            return $this->real->fetchAll($style, $col);
        }
        $style = $style ?? $this->_fetchMode;
        $rest = array_slice($this->rows, $this->pos);
        if ($style === \PDO::FETCH_COLUMN) {
            $this->pos = count($this->rows);
            return array_column($rest, $col ?? 0);
        }
        if ($style === \PDO::FETCH_KEY_PAIR && count($this->cols) === 2) {
            $this->pos = count($this->rows);
            $o = [];
            foreach ($rest as $r) {
                $o[$r[0]] = $r[1];
            }
            return $o;
        }
        if (!in_array($style, [\PDO::FETCH_NUM, \PDO::FETCH_ASSOC, \PDO::FETCH_BOTH, \PDO::FETCH_OBJ], true)) {
            return $this->realStmt()->fetchAll($style, $col);
        }
        $this->pos = count($this->rows);
        if ($style === \PDO::FETCH_NUM) {
            return $rest;
        }
        $o = [];
        foreach ($rest as $r) {
            $o[] = $this->conv($r, $style);
        }
        return $o;
    }

    public function fetchColumn($col = 0)
    {
        if ($this->real !== null) {
            return $this->real->fetchColumn($col);
        }
        if ($this->pos >= count($this->rows)) {
            return false;
        }
        $r = $this->rows[$this->pos++];
        return array_key_exists($col, $r) ? $r[$col] : false;
    }

    public function fetchObject($class = 'stdClass', array $config = [])
    {
        if ($this->real !== null || $class !== 'stdClass') {
            return $this->realStmt()->fetchObject($class, $config);
        }
        return $this->fetch(\PDO::FETCH_OBJ);
    }

    #[\ReturnTypeWillChange]
    public function getIterator()
    {
        if ($this->real !== null) {
            return $this->real->getIterator();
        }
        $o = [];
        while (($r = $this->fetch()) !== false) {
            $o[] = $r;
        }
        return new \ArrayIterator($o);
    }

    public function rowCount()
    {
        return $this->real !== null ? $this->real->rowCount() : count($this->rows);
    }

    public function columnCount()
    {
        return count($this->cols);
    }

    public function closeCursor()
    {
        return true;
    }

    public function setFetchMode($mode)
    {
        $this->_fetchMode = $mode;
        if ($this->real !== null) {
            $this->real->setFetchMode($mode);
        }
        return true;
    }

    public function nextRowset()
    {
        return false;
    }

    public function errorCode()
    {
        return '00000';
    }

    public function errorInfo()
    {
        return ['00000', null, null];
    }

    public function getColumnMeta($column)
    {
        return ['name' => $this->cols[$column] ?? null];
    }

    public function execute(?array $params = null)
    {
        return true;
    }

    public function _execute(?array $params = null)
    {
        return true;
    }

    public function getDriverStatement()
    {
        return $this->realStmt()->getDriverStatement();
    }

    public function getAttribute($key)
    {
        return false;
    }

    public function setAttribute($key, $val)
    {
        return false;
    }
}
