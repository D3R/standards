<?php

// Analysis-only patches for the reviewed, source-hash-guarded finder contracts.
// Never include this file in a runtime autoload list.
/** @property-read mixed $id */
class D3R_Model implements D3R_Model_Interface
{
    /**
     * @param string $name
     * @return D3R_Model_Field_Abstract|null
     */
    public function field($name)
    {
    }

    /** @return array<mixed>|false */
    public function getImportModeOptions()
    {
    }

    /** @return array<mixed>|false */
    public function getImportInsertOptions()
    {
    }

    /** @return array<mixed>|false */
    public function getLinkedImportInsertOptions()
    {
    }

    /** @return array<mixed> */
    public function getImportableFields()
    {
    }

    /**
     * @param mixed $whereOrId Numeric identifier or query condition.
     * @param mixed[] $params Query bindings.
     * @param mixed $limit Legacy query limit, compared loosely with one.
     * @return static|D3R_Model_Collection<static>|false
     */
    public static function find($whereOrId = 'all', $params = [], $limit = false)
    {
    }

    /**
     * Preserve failure and collection results instead of promising only static.
     *
     * @param mixed $id Scalar identifier or identifier array.
     * @return ($id is array ? D3R_Model_Collection<static>|false : static|false)
     */
    public static function findById($id)
    {
    }

    /**
     * @param mixed $id Scalar identifier or identifier array.
     * @return ($id is array ? D3R_Model_Collection<static>|false : static|false)
     */
    public static function findFirstById($id)
    {
    }

    /**
     * @param mixed $whereOrId Query or identifier.
     * @param mixed[] $params Query bindings, whose runtime values are not constrained by the finder.
     * @return static|false
     */
    public static function findFirst($whereOrId = 'all', $params = [])
    {
    }

    /**
     * @param mixed $sql SQL or select object.
     * @param mixed[] $params Query bindings, whose runtime values are not constrained by the finder.
     * @return static|false
     */
    public static function findFirstBySql($sql, $params = [])
    {
    }

    /**
     * @param mixed $sql SQL or select object.
     * @param mixed[] $params Query bindings, whose runtime values are not constrained by the finder.
     * @return D3R_Model_Collection<static>|false
     */
    public static function findBySql($sql, $params = [])
    {
    }

    /** @return D3R_Model_Collection<static> */
    public static function getCollection()
    {
    }
}

/**
 * @template T of D3R_Model = D3R_Model
 * @implements ArrayAccess<int, T|false>
 * @implements IteratorAggregate<int, T|false>
 */
class D3R_Model_Collection implements ArrayAccess, IteratorAggregate, Countable
{
    /** @param T $model Collection model prototype. */
    public function __construct(D3R_Model $model)
    {
    }

    /** @return Traversable<int, T|false> */
    public function getIterator(): Traversable
    {
    }

    /** @return array<int, T|false> */
    public function toArray()
    {
    }

    /** @return T|false */
    public function offsetGet($key)
    {
    }

    /** @return T|false */
    public function current()
    {
    }

    /**
     * @param string $field Field name used for matching.
     * @param mixed $value Lookup value compared by the collection.
     * @return T|false
     */
    public function firstByField($field, $value)
    {
    }
}

interface D3R_Model_Interface
{
}

abstract class D3R_Model_Field_Abstract
{
}
