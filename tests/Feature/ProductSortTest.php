<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** GET /api/products/limit?sort=&dir= (Windows product table sorting). */
class ProductSortTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('products')->where('prd_no', 'P1')->update(['prd_nom' => 'Zèbre', 'prd_qte' => 5]);
        DB::table('products')->where('prd_no', 'P2')->update(['prd_nom' => 'Abricot', 'prd_qte' => 50]);
    }

    private function order(string $qs): array
    {
        return array_column($this->asAdmin('GET', '/api/products/limit?limit=10&offset=0' . $qs)->assertOk()->json('data'), 'prd_no');
    }

    public function test_sorts_by_name_and_quantity_both_ways(): void
    {
        $this->assertSame(['P2', 'P1'], $this->order('&sort=prd_nom'));
        $this->assertSame(['P1', 'P2'], $this->order('&sort=prd_nom&dir=desc'));
        $this->assertSame(['P1', 'P2'], $this->order('&sort=prd_qte'));
        $this->assertSame(['P2', 'P1'], $this->order('&sort=prd_qte&dir=desc'));
    }

    public function test_unknown_sort_column_is_ignored(): void
    {
        $this->assertCount(2, $this->order('&sort=prd_nom;drop table products'));
        $this->assertCount(2, $this->order('&sort=usr_pas'));
    }
}
