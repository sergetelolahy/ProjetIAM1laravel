<?php

namespace App\Http\Controllers;

use App\Models\Produit;
use App\Services\IAService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class IAController extends Controller
{
    public function __construct(protected IAService $iaService)
    {
    }

    public function process(Request $request)
    {
        $message = $request->input('message');

        if (! is_string($message) || trim($message) === '') {
            $decoded = json_decode($request->getContent(), true);
            if (is_array($decoded) && isset($decoded['message'])) {
                $message = (string) $decoded['message'];
            }
        }

        if (! is_string($message) || trim($message) === '') {
            return response()->json([
                'ia_result' => [
                    'action' => 'inconnue',
                    'entity' => 'produit',
                    'message' => 'Le message est vide.',
                ],
            ], 422);
        }

        $normalizedMessage = mb_strtolower(trim($message), 'UTF-8');
        $pendingDelete = $request->session()->get('pending_delete_produit');

        if (is_array($pendingDelete)) {
            $pendingResult = $this->iaService->process($message);
            $pendingAction = strtolower((string) ($pendingResult['action'] ?? 'inconnue'));
            Log::info('IAController: action de confirmation reçue', [
                'action' => $pendingAction,
                'pending_delete' => $pendingDelete,
            ]);

            if ($pendingAction === 'confirmer') {
                $produit = Produit::find($pendingDelete['id'] ?? null);
                $request->session()->forget('pending_delete_produit');

                if (! $produit) {
                    return response()->json(['ia_result' => [
                        'action' => 'supprimer',
                        'entity' => 'produit',
                        'message' => 'Le produit à supprimer n’existe plus.',
                    ]]);
                }

                $deleted = $produit->only(['id', 'nom', 'prix', 'stock']);
                if (! $produit->delete()) {
                    Log::error('IAController: échec de la suppression confirmée', ['produit' => $deleted]);
                    return response()->json(['ia_result' => [
                        'action' => 'supprimer',
                        'entity' => 'produit',
                        'message' => 'La suppression n’a pas été effectuée.',
                    ]]);
                }

                Log::info('IAController: action exécutée', ['action' => 'supprimer', 'produit' => $deleted]);
                return response()->json(['ia_result' => [
                    'action' => 'supprimer',
                    'entity' => 'produit',
                    'data' => $deleted,
                    'message' => 'Produit supprimé avec succès.',
                ]]);
            }

            $request->session()->forget('pending_delete_produit');

            if ($pendingAction === 'annuler') {
                Log::info('IAController: action exécutée', ['action' => 'annuler']);
                return response()->json(['ia_result' => [
                    'action' => 'annuler',
                    'entity' => 'produit',
                    'message' => 'Suppression annulée.',
                ]]);
            }

            Log::info('IAController: suppression en attente annulée par une autre commande', [
                'previous_action' => 'supprimer',
                'new_action' => $pendingAction,
            ]);

            return response()->json(['ia_result' => [
                'action' => 'annuler',
                'entity' => 'produit',
                'message' => 'Suppression annulée. La nouvelle commande n’a pas été exécutée.',
            ]]);
        }

        try {
            $iaResult = $this->iaService->process($message);
            Log::info('IAController: réponse IA normalisée', ['payload' => $iaResult]);
            $result = $this->executeProduitAction($iaResult, $request);

            return response()->json(['ia_result' => $result], 200);
        } catch (\Throwable $e) {
            Log::error('IAController: erreur pendant le traitement de l’IA', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['ia_result' => [
                'action' => 'inconnue',
                'entity' => 'produit',
                'message' => 'Une erreur interne s’est produite pendant le traitement de l’IA.',
            ]], 200);
        }
    }

    protected function executeProduitAction(array $payload, Request $request): array
    {
        $action = strtolower((string) ($payload['action'] ?? ''));
        $entityValue = (string) ($payload['entity'] ?? 'produit');
        $entity = $this->normalizeEntity($entityValue);
        $nested = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $flat = array_diff_key($payload, array_flip(['action', 'entity', 'message', 'data']));
        $data = $this->normalizeProductPayload(array_merge($nested, $flat));

        if ($entity === '' && in_array($action, ['ajouter', 'modifier', 'supprimer'], true)) {
            $entity = 'produit';
        }

        if (! in_array($entity, ['produit'], true)) {
            return [
                'action' => $action,
                'entity' => $entity ?: 'produit',
                'message' => 'L\'entité demandée n\'est pas prise en charge.',
            ];
        }

        $result = match ($action) {
            'ajouter' => $this->createProduit($data),
            'modifier' => $this->updateProduit($data),
            'supprimer' => $this->deleteProduit($data, $request),
            'rechercher' => $this->searchProduits($data),
            'confirmer' => [
                'action' => 'confirmer',
                'entity' => 'produit',
                'message' => 'Aucune suppression n’est en attente.',
            ],
            'annuler' => [
                'action' => 'annuler',
                'entity' => 'produit',
                'message' => 'Aucune suppression n’est en attente.',
            ],
            default => [
                'action' => 'inconnue',
                'entity' => 'produit',
                'message' => 'Action inconnue ou demande non prise en charge.',
            ],
        };

        Log::info('IAController: action exécutée', [
            'action' => $action,
            'result' => $result,
        ]);

        return $result;
    }

    protected function normalizeProductPayload(array $data): array
    {
        $aliases = [
            'id' => ['id', 'product_id', 'produit_id'],
            'ancien_nom' => [
                'ancien_nom',
                'old_name',
                'old_nom',
                'nom_actuel',
                'current_name',
                'current_nom',
                'existing_name',
                'product_name_before',
            ],
            'nom' => [
                'nom',
                'name',
                'product_name',
                'produit',
                'title',
            ],
            'nouveau_nom' => [
                'nouveau_nom',
                'new_name',
                'new_nom',
                'nom_nouveau',
                'nom_modifie',
            ],
            'prix' => [
                'nouveau_prix',
                'new_price',
                'new_prix',
                'prix_nouveau',
                'prix_modifie',
                'prix',
                'price',
                'montant',
                'amount',
            ],
            'stock' => [
                'nouveau_stock',
                'new_stock',
                'new_quantity',
                'quantite_nouveau',
                'stock_nouveau',
                'stock',
                'quantity',
                'quantite',
                'qty',
            ],
        ];

        $normalized = [];

        foreach ($aliases as $target => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $data) && $data[$key] !== null && ! array_key_exists($target, $normalized)) {
                    $value = $data[$key];
                    if (in_array($target, ['nom', 'ancien_nom'], true) && is_string($value)) {
                        $value = $this->normalizeProductName($value);
                    }
                    $normalized[$target] = $value;
                    break;
                }
            }
        }

        return $normalized;
    }

    protected function normalizeProductName(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return '';
        }

        $words = preg_split('/\s+/', $trimmed, -1, PREG_SPLIT_NO_EMPTY);

        if ($words === false || $words === []) {
            return $trimmed;
        }

        $normalized = array_map(static function (string $word): string {
            $word = preg_replace('/[^\pL\pN]+/u', '', $word);

            if ($word === '') {
                return '';
            }

            return mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8')
                .mb_strtolower(mb_substr($word, 1, null, 'UTF-8'), 'UTF-8');
        }, $words);

        return implode(' ', array_filter($normalized, static fn ($value) => $value !== ''));
    }

    protected function normalizeEntity(string $value): string
    {
        $normalized = strtolower(trim($value));
        $normalized = preg_replace('/[^a-z]/', '', $normalized);

        $map = [
            'produit' => 'produit',
            'produits' => 'produit',
            'product' => 'produit',
            'products' => 'produit',
        ];

        return $map[$normalized] ?? $normalized;
    }

    protected function createProduit(array $data): array
    {
        $payload = [
            'nom' => $data['nom'] ?? null,
            'prix' => $this->coerceNumeric($data['prix'] ?? null),
            'stock' => $this->coerceNumeric($data['stock'] ?? null),
        ];

        $validator = Validator::make($payload, [
            'nom' => ['required', 'string', 'max:255'],
            'prix' => ['required', 'numeric', 'min:0'],
            'stock' => ['required', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            return [
                'action' => 'ajouter',
                'entity' => 'produit',
                'message' => 'Données invalides : '.$validator->errors()->first(),
            ];
        }

        $validated = $validator->validated();
        $validated['nom'] = $this->normalizeProductName((string) $validated['nom']);

        $produit = Produit::create($validated);

        return [
            'action' => 'ajouter',
            'entity' => 'produit',
            'data' => $produit->toArray(),
            'message' => 'Produit créé avec succès.',
        ];
    }

    protected function updateProduit(array $data): array
    {
        $target = $this->resolveProduitTarget($data);

        if (($target['status'] ?? '') !== 'found') {
            return [
                'action' => 'modifier',
                'entity' => 'produit',
                'message' => $target['message'] ?? 'Précisez un identifiant ou un nom de produit unique.',
            ];
        }

        $produit = $target['produit'];
        $updates = [];

        $nouveauNom = $data['nouveau_nom'] ?? null;
        if ($nouveauNom === null && isset($data['id']) && array_key_exists('nom', $data)) {
            $nouveauNom = $data['nom'];
        }

        if ($nouveauNom !== null && trim((string) $nouveauNom) !== '') {
            $updates['nom'] = $this->normalizeProductName((string) $nouveauNom);
        }
        if (array_key_exists('prix', $data) && $data['prix'] !== null) {
            $updates['prix'] = $this->coerceNumeric($data['prix']);
        }
        if (array_key_exists('stock', $data) && $data['stock'] !== null) {
            $updates['stock'] = $this->coerceNumeric($data['stock']);
        }

        if ($updates === []) {
            return [
                'action' => 'modifier',
                'entity' => 'produit',
                'message' => 'Aucune modification à appliquer. Indiquez le nouveau nom, prix ou stock.',
            ];
        }

        $validator = Validator::make($updates, [
            'nom' => ['sometimes', 'string', 'max:255'],
            'prix' => ['sometimes', 'numeric', 'min:0'],
            'stock' => ['sometimes', 'integer', 'min:0'],
        ]);

        if ($validator->fails()) {
            return [
                'action' => 'modifier',
                'entity' => 'produit',
                'message' => 'Données invalides : '.$validator->errors()->first(),
            ];
        }

        $validated = $validator->validated();

        foreach ($validated as $field => $value) {
            if ((string) $produit->{$field} === (string) $value) {
                unset($validated[$field]);
            }
        }

        if ($validated === []) {
            return [
                'action' => 'modifier',
                'entity' => 'produit',
                'message' => 'Aucune modification à appliquer.',
            ];
        }

        if (! $produit->update($validated)) {
            Log::error('IAController: échec de la mise à jour', ['id' => $produit->id, 'updates' => $validated]);
            return [
                'action' => 'modifier',
                'entity' => 'produit',
                'message' => 'La mise à jour n’a pas été appliquée en base.',
            ];
        }

        return [
            'action' => 'modifier',
            'entity' => 'produit',
            'data' => $produit->fresh()->toArray(),
            'message' => 'Produit mis à jour avec succès.',
        ];
    }

    protected function deleteProduit(array $data, Request $request): array
    {
        $target = $this->resolveProduitTarget($data);

        if (($target['status'] ?? '') !== 'found') {
            return [
                'action' => 'supprimer',
                'entity' => 'produit',
                'message' => $target['message'] ?? 'Précisez un identifiant ou un nom de produit unique.',
            ];
        }

        $produit = $target['produit'];

        $request->session()->put('pending_delete_produit', [
            'id' => $produit->id,
            'nom' => $produit->nom,
        ]);

        return [
            'action' => 'supprimer',
            'entity' => 'produit',
            'needs_confirmation' => true,
            'data' => $produit->toArray(),
            'message' => 'Confirmer la suppression du produit « '.$produit->nom.' » (ID '.$produit->id.') ?',
        ];
    }

    protected function findProduitByName(string $nom): ?Produit
    {
        $normalized = $this->normalizeProductName($nom);

        if ($normalized === '') {
            return null;
        }

        $exact = Produit::query()
            ->whereRaw('LOWER(nom) = ?', [strtolower($normalized)])
            ->first();

        if ($exact) {
            return $exact;
        }

        return Produit::query()
            ->whereRaw('LOWER(nom) LIKE ?', ['%'.strtolower($normalized).'%'])
            ->first();
    }

    protected function searchProduits(array $data): array
    {
        $query = Produit::query();

        if (! empty($data['id'])) {
            $validator = Validator::make(['id' => $data['id']], ['id' => ['required', 'integer', 'min:1']]);
            if ($validator->fails()) {
                return [
                    'action' => 'rechercher',
                    'entity' => 'produit',
                    'data' => [],
                    'message' => 'Identifiant de produit invalide.',
                ];
            }

            $query->where('id', (int) $data['id']);
        } elseif (! empty($data['nom']) && is_string($data['nom'])) {
            $nomValidator = Validator::make(['nom' => $data['nom']], ['nom' => ['required', 'string', 'max:255']]);
            if ($nomValidator->fails()) {
                return [
                    'action' => 'rechercher',
                    'entity' => 'produit',
                    'data' => [],
                    'message' => 'Nom de produit invalide.',
                ];
            }

            $nom = mb_strtolower(trim((string) $data['nom']), 'UTF-8');
            $query->whereRaw('LOWER(nom) LIKE ?', ['%'.$nom.'%']);
        }

        $produits = $query
            ->orderBy('id', 'desc')
            ->limit(20)
            ->get(['id', 'nom', 'prix', 'stock']);

        if ($produits->isEmpty()) {
            return [
                'action' => 'rechercher',
                'entity' => 'produit',
                'data' => [],
                'message' => 'Aucun produit trouvé.',
            ];
        }

        return [
            'action' => 'rechercher',
            'entity' => 'produit',
            'data' => $produits->toArray(),
            'message' => 'Produits trouvés : '.$produits->count().'.',
        ];
    }

    protected function normalizeStockValue(mixed $value): float
    {
        $numeric = $this->coerceNumeric($value);

        return $numeric ?? 0.0;
    }

    protected function coerceNumeric(mixed $value): ?float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }

            if (preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*$/u', $trimmed, $matches)) {
                return (float) str_replace(',', '.', $matches[1]);
            }
        }

        return null;
    }

    protected function resolveProduitTarget(array $data): array
    {
        $id = $data['id'] ?? null;

        if ($id !== null && $id !== '') {
            $validator = Validator::make(['id' => $id], ['id' => ['required', 'integer', 'min:1']]);
            if (! $validator->fails()) {
                $produit = Produit::find((int) $id);

                if ($produit) {
                    return ['status' => 'found', 'produit' => $produit];
                }
            }

            $fallbackName = $data['ancien_nom'] ?? $data['nom'] ?? null;
            if (! is_string($fallbackName) || trim($fallbackName) === '') {
                return ['status' => 'invalid', 'message' => 'L’identifiant du produit est invalide.'];
            }
        }

        $nom = $data['ancien_nom'] ?? $data['nom'] ?? null;
        $nameValidator = Validator::make(['nom' => $nom], ['nom' => ['required', 'string', 'max:255']]);
        if ($nameValidator->fails()) {
            return ['status' => 'invalid', 'message' => 'Aucun identifiant ou nom valide fourni. Précisez le produit à modifier ou supprimer.'];
        }

        $normalized = mb_strtolower(trim((string) $nom), 'UTF-8');
        $produits = Produit::query()->get(['id', 'nom', 'prix', 'stock']);
        $exact = $produits->filter(
            static fn (Produit $produit): bool => mb_strtolower(trim((string) $produit->nom), 'UTF-8') === $normalized
        )->values();

        $matches = $exact->count() > 0
            ? $exact
            : $produits->filter(
                static fn (Produit $produit): bool => str_contains(mb_strtolower((string) $produit->nom, 'UTF-8'), $normalized)
            )->values();

        if ($matches->count() === 0) {
            return ['status' => 'none', 'message' => 'Aucun produit ne correspond à ce nom, sans tenir compte de la casse. Précisez un nom ou utilisez l’identifiant.'];
        }

        if ($matches->count() > 1) {
            return ['status' => 'ambiguous', 'message' => 'Plusieurs produits correspondent à ce nom. Précisez l’identifiant du produit.'];
        }

        return ['status' => 'found', 'produit' => $matches->first()];
    }
}
