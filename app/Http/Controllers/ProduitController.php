<?php

namespace App\Http\Controllers;

use App\Models\Produit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ProduitController extends Controller
{
    public function index(Request $request)
    {
        $query = Produit::query();

        if ($request->filled('search')) {
            $query->where('nom', 'like', '%'.$request->search.'%');
        }

        $produits = $query->orderBy('id', 'desc')->get();

        return response()->json([
            'produits' => $produits,
            'count' => $produits->count(),
        ]);
    }

    public function store(Request $request)
    {
        $payload = $this->resolvePayload($request);

        $validated = Validator::make($payload, [
            'nom' => ['required', 'string', 'max:255'],
            'prix' => ['required', 'numeric', 'min:0'],
            'stock' => ['required', 'numeric', 'min:0'],
        ])->validate();

        $produit = Produit::create($validated);

        return response()->json([
            'message' => 'Produit créé avec succès.',
            'produit' => $produit,
        ], 201);
    }

    protected function resolvePayload(Request $request): array
    {
        $data = $request->all();
        if (is_array($data) && ! empty($data)) {
            return $data;
        }

        $raw = $request->getContent();
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && ! empty($decoded)) {
                return $decoded;
            }
        }

        if ($request->query->count() > 0) {
            return $request->query->all();
        }

        return [];
    }

    public function show(string $id)
    {
        $produit = Produit::findOrFail($id);

        return response()->json([
            'produit' => $produit,
        ]);
    }

    public function update(Request $request, string $id)
    {
        $produit = Produit::findOrFail($id);
        $payload = $this->resolvePayload($request);

        Log::info('ProduitController.update: requête reçue', [
            'id' => $id,
            'payload' => $payload,
            'route' => $request->route()?->getName(),
        ]);

        $aliases = [
            'nom' => ['nouveau_nom', 'new_nom', 'new_name', 'nom'],
            'prix' => ['nouveau_prix', 'new_prix', 'new_price', 'prix'],
            'stock' => ['nouveau_stock', 'new_stock', 'new_quantity', 'stock'],
        ];

        foreach ($aliases as $target => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $payload)) {
                    $payload[$target] = $payload[$key];
                    break;
                }
            }
        }

        if (array_key_exists('nouveau_nom', $payload)) {
            $payload['nom'] = $payload['nouveau_nom'];
        }

        unset($payload['nouveau_nom'], $payload['new_nom'], $payload['new_name'], $payload['nouveau_prix'], $payload['new_prix'], $payload['new_price'], $payload['nouveau_stock'], $payload['new_stock'], $payload['new_quantity']);

        $validated = Validator::make($payload, [
            'nom' => ['sometimes', 'string', 'max:255'],
            'prix' => ['sometimes', 'numeric', 'min:0'],
            'stock' => ['sometimes', 'numeric', 'min:0'],
        ])->validate();

        Log::info('ProduitController.update: données validées', ['validated' => $validated]);

        if ($validated === []) {
            return response()->json([
                'message' => 'Aucune modification à appliquer.',
                'produit' => $produit->fresh(),
            ], 422);
        }

        $original = $produit->only(array_keys($validated));
        $hasChanges = false;

        foreach ($validated as $field => $value) {
            if (! array_key_exists($field, $original) || $original[$field] != $value) {
                $hasChanges = true;
                break;
            }
        }

        Log::info('ProduitController.update: comparaison', [
            'original' => $original,
            'validated' => $validated,
            'hasChanges' => $hasChanges,
        ]);

        if (! $hasChanges) {
            return response()->json([
                'message' => 'Aucune modification à appliquer.',
                'produit' => $produit->fresh(),
            ], 422);
        }

        DB::enableQueryLog();
        $updated = $produit->update($validated);
        Log::info('ProduitController.update: résultat de update', [
            'updated' => $updated,
            'sql' => DB::getQueryLog(),
            'fresh' => $produit->fresh()->toArray(),
        ]);

        if (! $updated) {
            return response()->json([
                'message' => 'La mise à jour n’a pas été appliquée en base.',
                'produit' => $produit->fresh(),
            ], 500);
        }

        return response()->json([
            'message' => 'Produit mis à jour avec succès.',
            'produit' => $produit->fresh(),
        ]);
    }

    public function destroy(string $id)
    {
        $produit = Produit::findOrFail($id);

        Log::info('ProduitController.destroy: requête reçue', [
            'id' => $id,
            'produit_avant' => $produit->toArray(),
        ]);

        DB::enableQueryLog();
        $deleted = $produit->delete();
        Log::info('ProduitController.destroy: résultat de delete', [
            'deleted' => $deleted,
            'sql' => DB::getQueryLog(),
        ]);

        if (! $deleted) {
            return response()->json([
                'message' => 'La suppression n’a pas été effectuée.',
                'produit' => $produit,
            ], 500);
        }

        return response()->json([
            'message' => 'Produit supprimé avec succès.',
            'produit' => $produit,
        ]);
    }

    public function search(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $query = Produit::query();

        if ($request->filled('search')) {
            $query->where('nom', 'like', '%'.$request->search.'%');
        }

        $produits = $query->orderBy('id', 'desc')->get();

        return response()->json([
            'produits' => $produits,
            'count' => $produits->count(),
        ]);
    }
}
