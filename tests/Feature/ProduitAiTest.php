<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProduitAiTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_endpoint_creates_a_product_from_ollama_response(): void
    {
        Http::fake([
            'http://localhost:11434/api/chat' => Http::response([
                'message' => [
                    'content' => json_encode([
                        'action' => 'create',
                        'entity' => 'produit',
                        'data' => [
                            'nom' => 'Ordinateur Portable',
                            'prix' => 1200.50,
                            'stock' => 10,
                        ],
                    ]),
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/ai', [
            'message' => 'Crée le produit ordinateur portable pour 1200.50 et 10 en stock.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('ia_result.action', 'ajouter');
        $this->assertDatabaseHas('produits', [
            'nom' => 'Ordinateur Portable',
            'prix' => '1200.50',
            'stock' => 10,
        ]);
    }

    public function test_ai_endpoint_handles_ollama_connection_failure_gracefully(): void
    {
        Http::fake([
            'http://localhost:11434/api/chat' => function () {
                throw new ConnectionException('Failed to connect to localhost port 11434');
            },
        ]);

        $response = $this->postJson('/api/ai', [
            'message' => 'Crée le produit test fallback',
        ]);

        $response->assertOk();
        $response->assertJsonPath('ia_result.action', 'inconnue');
        $response->assertJsonPath('ia_result.entity', 'produit');
        $this->assertDatabaseMissing('produits', [
            'nom' => 'test fallback',
        ]);
    }

    public function test_ai_endpoint_normalizes_english_fields_and_rejects_empty_names(): void
    {
        Http::fake([
            'http://localhost:11434/api/chat' => Http::response([
                'message' => [
                    'content' => json_encode([
                        'action' => 'create',
                        'entity' => 'produit',
                        'data' => [
                            'name' => 'Dell Inspiron',
                            'price' => '2500000',
                            'quantity' => '5',
                        ],
                    ]),
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/ai', [
            'message' => 'Crée le produit Dell Inspiron pour 2500000 et stock 5.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('ia_result.action', 'ajouter');
        $this->assertDatabaseHas('produits', [
            'nom' => 'Dell Inspiron',
            'prix' => '2500000.00',
            'stock' => 5,
        ]);

        Http::fake([
            'http://localhost:11434/api/chat' => Http::response([
                'message' => [
                    'content' => json_encode([
                        'action' => 'create',
                        'entity' => 'produit',
                        'data' => [
                            'name' => '',
                            'price' => '0',
                            'quantity' => '0',
                        ],
                    ]),
                ],
            ], 200),
        ]);

        $invalidResponse = $this->postJson('/api/ai', [
            'message' => 'Crée un produit vide pour vérifier la validation.',
        ]);

        $invalidResponse->assertOk();
        $invalidResponse->assertJsonPath('ia_result.action', 'ajouter');
        $this->assertDatabaseMissing('produits', [
            'nom' => '',
        ]);
    }

    public function test_ai_endpoint_updates_existing_product_when_values_change(): void
    {
        $produit = \App\Models\Produit::create([
            'nom' => 'Laptop',
            'prix' => 500,
            'stock' => 4,
        ]);

        Http::fake([
            'http://localhost:11434/api/chat' => Http::response([
                'message' => [
                    'content' => json_encode([
                        'action' => 'update',
                        'entity' => 'produit',
                        'data' => [
                            'id' => $produit->id,
                            'nom' => 'Laptop Pro',
                            'prix' => 650,
                            'stock' => 8,
                        ],
                    ]),
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/ai', [
            'message' => 'Modifie le produit Laptop en Laptop Pro à 650 et stock 8.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('ia_result.action', 'modifier');
        $this->assertDatabaseHas('produits', [
            'id' => $produit->id,
            'nom' => 'Laptop Pro',
            'prix' => '650.00',
            'stock' => 8,
        ]);
    }

    public function test_ai_endpoint_updates_existing_product_by_name_when_id_is_invalid(): void
    {
        $produit = \App\Models\Produit::create([
            'nom' => 'Dell',
            'prix' => 2500000,
            'stock' => 5,
        ]);

        Http::fake([
            '*' => Http::response([
                'ia_result' => [
                    'action' => 'modifier',
                    'id' => 0,
                    'nom' => 'Dell',
                    'nouveau_nom' => null,
                    'prix' => 2700000,
                    'stock' => null,
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/ai', [
            'message' => 'Modifie le prix du produit Dell à 2700000.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('ia_result.action', 'modifier');
        $this->assertDatabaseHas('produits', [
            'id' => $produit->id,
            'nom' => 'Dell',
            'prix' => '2700000.00',
            'stock' => 5,
        ]);
    }

    public function test_direct_update_endpoint_accepts_nouveau_nom_alias(): void
    {
        $produit = \App\Models\Produit::create([
            'nom' => 'TV',
            'prix' => 300,
            'stock' => 2,
        ]);

        $response = $this->putJson('/api/produits/'.$produit->id, [
            'nom' => 'TV',
            'nouveau_nom' => 'TV Ultra',
            'prix' => 500,
            'stock' => 5,
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('produits', [
            'id' => $produit->id,
            'nom' => 'TV Ultra',
            'prix' => '500.00',
            'stock' => 5,
        ]);
    }

    public function test_ai_endpoint_deletes_existing_product_by_name(): void
    {
        \App\Models\Produit::create([
            'nom' => 'Camera',
            'prix' => 300,
            'stock' => 7,
        ]);

        Http::fake([
            'http://localhost:11434/api/chat' => Http::sequence()
                ->push([
                    'message' => ['content' => json_encode([
                        'action' => 'delete',
                        'entity' => 'produit',
                        'data' => ['id' => 0, 'nom' => 'Camera'],
                    ])],
                ], 200)
                ->push([
                    'message' => ['content' => json_encode([
                        'action' => 'confirmer',
                    ])],
                ], 200),
        ]);

        $response = $this->postJson('/api/ai', [
            'message' => 'Supprime le produit Camera.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('ia_result.action', 'supprimer');
        $response->assertJsonPath('ia_result.needs_confirmation', true);
        $this->assertDatabaseHas('produits', ['nom' => 'Camera']);

        $confirmation = $this->postJson('/api/ai', ['message' => 'oui']);
        $confirmation->assertOk();
        $confirmation->assertJsonPath('ia_result.action', 'supprimer');
        $this->assertDatabaseMissing('produits', ['nom' => 'Camera']);
    }

    public function test_ai_endpoint_searches_products_by_partial_name(): void
    {
        \App\Models\Produit::create(['nom' => 'Ordinateur Portable', 'prix' => 500, 'stock' => 40]);
        \App\Models\Produit::create(['nom' => 'Ordinateur Bureau', 'prix' => 700, 'stock' => 12]);

        Http::fake([
            'http://localhost:11434/api/chat' => Http::response([
                'message' => [
                    'content' => json_encode([
                        'action' => 'search',
                        'entity' => 'produit',
                        'data' => ['nom' => 'ordinateur'],
                    ]),
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/ai', [
            'message' => 'Cherche les ordinateurs.',
        ]);

        $response->assertOk();
        $response->assertJsonPath('ia_result.action', 'rechercher');
        $this->assertCount(2, $response->json('ia_result.data'));
    }
}
