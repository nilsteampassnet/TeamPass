<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\ASN1\Util;

use const E_USER_DEPRECATED;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Exception\TooManyElementsException;
use function sprintf;
use WeakMap;

/**
 * Elements decoded from one input.
 *
 * A call of `Element::fromDER()` made while no budget is in force opens one, and every element decoded until it
 * returns is charged to it. The tagged elements it decodes hold it until their content is decoded: the first
 * decoding of that content by `implicit()` or `explicit()` is charged to the input, in whatever order, against the
 * limit in force when the input began to be decoded. Content decoded again, and the content of a tagged element made
 * in code, is a new input with a budget of its own.
 *
 * The count of a budget is kept outside the object, and every tagged element holds a budget, so that elements decoded
 * from the same data, or made in code from it, still compare equal with ==.
 *
 * @internal
 */
final class ElementBudget
{
    private static ?self $current = null;

    private static int $count = 0;

    private static ?int $limit = null;

    /**
     * Whether a tagged element holds the budget in force, whose count must then outlive its decoding.
     */
    private static bool $held = false;

    private static ?self $none = null;

    /**
     * Count and limit of each budget that is not in force.
     *
     * @var null|WeakMap<self, array{int, null|int}>
     */
    private static ?WeakMap $paused = null;

    private function __construct()
    {
    }

    /**
     * Budget in force, null outside of a decoding.
     */
    public static function current(): ?self
    {
        return self::$current;
    }

    /**
     * Budget of no input, held by the tagged elements made in code and by those whose content has been decoded.
     */
    public static function none(): self
    {
        return self::$none ??= new self();
    }

    /**
     * Budget for a tagged element decoded now to hold: the one in force, or none() outside of a decoding.
     */
    public static function hold(): self
    {
        self::$held = true;
        return self::$current ?? self::none();
    }

    /**
     * Put the given budget in force, or a new one with the limit chosen now when it is null or none().
     *
     * @return null|self The budget it replaces, to be given back to leave() once the decoding is over
     */
    public static function enter(?self $budget = null): ?self
    {
        $previous = self::$current;
        if ($budget === null || $budget === self::$none) {
            self::pause();
            self::open();
        } elseif ($budget !== $previous) {
            self::pause();
            self::resume($budget);
        }
        return $previous;
    }

    /**
     * Put back the budget that enter() replaced.
     */
    public static function leave(?self $previous): void
    {
        if ($previous === self::$current) {
            return;
        }
        if (self::$held) {
            self::pause();
        }
        if ($previous === null) {
            self::close();
        } else {
            self::resume($previous);
        }
    }

    /**
     * Run a decoding that charges every element it decodes, including those of the data it decodes out of the
     * elements it reads, to the budget in force, or to a new one when none is.
     *
     * @template T
     *
     * @param callable(): T $decode
     *
     * @return T
     */
    public static function share(callable $decode): mixed
    {
        $previous = self::enter(self::$current);
        try {
            return $decode();
        } finally {
            self::leave($previous);
        }
    }

    /**
     * Count one more decoded element against the budget in force, or against a new one when none is.
     *
     * Beyond the limit, decoding stops with a TooManyElementsException. With no limit, going beyond
     * `Element::DEFAULT_MAX_ELEMENTS` triggers a deprecation notice, once for the input. The first element of a new
     * budget is always within it.
     *
     * @return bool Whether a new budget was put in force, to be left with leave(null) once the decoding is over
     */
    public static function charge(): bool
    {
        $opened = self::$current === null;
        if ($opened) {
            self::open();
        }
        ++self::$count;
        if (self::$limit !== null) {
            if (self::$count > self::$limit) {
                throw new TooManyElementsException(sprintf(
                    'Maximum allowed number of %d elements exceeded while decoding.',
                    self::$limit
                ));
            }
            return $opened;
        }
        if (self::$count === Element::DEFAULT_MAX_ELEMENTS + 1) {
            @trigger_error(sprintf(
                'Decoding more than %d elements from one input is deprecated and will be refused by default in '
                . '2.0.0. Cap the size of the input, or call Element::setMaxElements() to choose the limit.',
                Element::DEFAULT_MAX_ELEMENTS
            ), E_USER_DEPRECATED);
        }
        return $opened;
    }

    private static function open(): void
    {
        self::$current = new self();
        self::$count = 0;
        self::$limit = Element::maxElements();
        self::$held = false;
    }

    private static function resume(self $budget): void
    {
        self::$paused ??= new WeakMap();
        self::$current = $budget;
        [self::$count, self::$limit] = self::$paused[$budget] ?? [0, Element::maxElements()];
        self::$held = true;
    }

    /**
     * Keep the count of the budget in force, to be resumed later.
     */
    private static function pause(): void
    {
        if (self::$current !== null) {
            self::$paused ??= new WeakMap();
            self::$paused[self::$current] = [self::$count, self::$limit];
        }
    }

    private static function close(): void
    {
        self::$current = null;
        self::$count = 0;
        self::$limit = null;
        self::$held = false;
    }
}
