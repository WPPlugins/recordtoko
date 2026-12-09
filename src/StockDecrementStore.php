<?php
namespace RecordToko;

/**
 * Optional for a ProductStore (0.7.6): takes a copy off the shop stock in one
 * relative write, the way WooCommerce lowers the stock for a shop order (an
 * SQL decrement), instead of writing a stock computed from an earlier read.
 * A shop sale saved between that read and the write is then never written
 * over. A store without it keeps the absolute write from before 0.7.6.
 */
interface StockDecrementStore {
    /**
     * Takes one copy off the stock of a product that manages its stock.
     *
     * @return int|null the stock after the write; null when there was no copy
     *         left to take at the moment of the write (a shop sale took the
     *         last one first: the write is undone) or the product is gone
     */
    public function takeOneCopy( int $id ): ?int;
}
