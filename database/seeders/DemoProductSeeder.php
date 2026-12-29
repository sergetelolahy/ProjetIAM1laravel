<?php

namespace Database\Seeders;

use App\Models\Produit;
use Illuminate\Database\Seeder;

class DemoProductSeeder extends Seeder
{
    /**
     * Seed a small, repeatable catalog for demonstrations.
     */
    public function run(): void
    {
        $products = [
            ['nom' => 'Guitare', 'prix' => 85000, 'stock' => 8],
            ['nom' => 'Dell', 'prix' => 2500000, 'stock' => 5],
            ['nom' => 'Ordinateur Portable', 'prix' => 1200000, 'stock' => 10],
        ];

        foreach ($products as $product) {
            Produit::firstOrCreate(['nom' => $product['nom']], $product);
        }
    }
}