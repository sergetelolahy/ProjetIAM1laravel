<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class IAService
{
    public function process(string $message): array
    {
        $apiUrl = env('AI_SERVICE_URL', 'http://127.0.0.1:8015/ai');

        try {
            $response = Http::acceptJson()
                ->connectTimeout(10)
                ->timeout(120)
                ->post($apiUrl, [
                    'message' => $message,
                ]);

            $raw = $response->body();
            Log::info('IAService: réponse brute du service IA', ['raw' => $raw]);

            if ($response->successful()) {
                $payload = $response->json();
                $data = is_array($payload) && isset($payload['ia_result']) && is_array($payload['ia_result'])
                    ? $payload['ia_result']
                    : $payload;

                if (is_array($data) && ($data['action'] ?? null) !== null) {
                    return $this->normalizePayload($data);
                }
            }

            return $this->fallbackOllama($message);
        } catch (ConnectionException | RequestException | \Throwable $e) {
            Log::error('IAService: service IA indisponible', ['exception' => $e->getMessage()]);
            return $this->fallbackOllama($message);
        }
    }

    protected function fallbackOllama(string $message): array
    {
        try {
            $format = [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => ['ajouter', 'modifier', 'supprimer', 'rechercher', 'confirmer', 'annuler', 'inconnue']],
                    'id' => ['type' => ['integer', 'null']],
                    'nom' => ['type' => ['string', 'null']],
                    'nouveau_nom' => ['type' => ['string', 'null']],
                    'prix' => ['type' => ['number', 'null']],
                    'stock' => ['type' => ['integer', 'null']],
                ],
                'required' => ['action', 'id', 'nom', 'nouveau_nom', 'prix', 'stock'],
                'additionalProperties' => false,
            ];

            $response = Http::acceptJson()
                ->connectTimeout(10)
                ->timeout(120)
                ->post('http://localhost:11434/api/chat', [
                    'model' => 'qwen2.5:7b',
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => <<<'PROMPT'
Tu es un assistant strict de gestion des produits. Réponds uniquement en JSON valide avec exactement les clés : action, id, nom, nouveau_nom, prix, stock. N'ajoute aucun texte, commentaire ou bloc Markdown.

La valeur action est obligatoirement ajouter, modifier, supprimer, rechercher, confirmer, annuler ou inconnue.
- id : identifiant du produit ciblé, ou null.
- nom : nom actuel utilisé pour rechercher le produit, ou null.
- nouveau_nom : nouveau nom lors d'une modification, ou null.
- prix : nouveau prix lors d'une modification/ajout, ou null.
- stock : nouveau stock lors d'une modification/ajout, ou null.

Exemples :
{"action":"ajouter","id":null,"nom":"Ordinateur","nouveau_nom":null,"prix":500,"stock":40}
{"action":"modifier","id":null,"nom":"Ordinateur","nouveau_nom":null,"prix":550,"stock":null}
{"action":"modifier","id":3,"nom":null,"nouveau_nom":"Laptop","prix":null,"stock":25}
{"action":"supprimer","id":null,"nom":"Ordinateur","nouveau_nom":null,"prix":null,"stock":null}
{"action":"supprimer","id":3,"nom":null,"nouveau_nom":null,"prix":null,"stock":null}
{"action":"rechercher","id":null,"nom":"Ordinateur","nouveau_nom":null,"prix":null,"stock":null}
{"action":"rechercher","id":null,"nom":null,"nouveau_nom":null,"prix":null,"stock":null}
{"action":"confirmer","id":null,"nom":null,"nouveau_nom":null,"prix":null,"stock":null}
{"action":"annuler","id":null,"nom":null,"nouveau_nom":null,"prix":null,"stock":null}
{"action":"inconnue","id":null,"nom":null,"nouveau_nom":null,"prix":null,"stock":null}
PROMPT,
                        ],
                        [
                            'role' => 'user',
                            'content' => $message,
                        ],
                    ],
                    'stream' => false,
                    'format' => $format,
                    'options' => ['temperature' => 0],
                ]);

            $raw = $response->body();
            Log::info('IAService: réponse brute Ollama', ['raw' => $raw]);

            if ($response->failed()) {
                Log::error('IAService: Ollama a retourné une erreur', ['status' => $response->status(), 'raw' => $raw]);
                return [
                    'action' => 'inconnue',
                    'entity' => 'produit',
                    'message' => 'Erreur de connexion au modèle Ollama.',
                ];
            }

            $payload = $this->decodeOllamaResponse($response->json('message.content'));

            if (! is_array($payload)) {
                Log::error('IAService: réponse Ollama invalide', ['raw' => $raw]);
                return [
                    'action' => 'inconnue',
                    'entity' => 'produit',
                    'message' => 'La réponse de l\'IA est invalide.',
                ];
            }

            return $this->normalizePayload($payload);
        } catch (ConnectionException | RequestException | \Throwable $e) {
            Log::error('IAService: Ollama indisponible', ['exception' => $e->getMessage()]);
            return [
                'action' => 'inconnue',
                'entity' => 'produit',
                'message' => 'Ollama est indisponible ou a dépassé le délai. Veuillez réessayer plus tard.',
            ];
        }
    }

    protected function decodeOllamaResponse(mixed $content): ?array
    {
        if (! is_string($content)) {
            return null;
        }

        $content = trim($content);
        $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
        $content = preg_replace('/\s*```\s*$/i', '', $content);

        $decoded = json_decode($content, true);

        if (is_array($decoded)) {
            if (isset($decoded['ia_result']) && is_array($decoded['ia_result'])) {
                return $decoded['ia_result'];
            }

            return $decoded;
        }

        return null;
    }

    protected function normalizeAction(string $value): string
    {
        $normalized = strtolower(trim($value));
        $normalized = str_replace([' ', '-', '_'], '', $normalized);

        $map = [
            'ajouter' => 'ajouter',
            'create' => 'ajouter',
            'creer' => 'ajouter',
            'créer' => 'ajouter',
            'modifier' => 'modifier',
            'update' => 'modifier',
            'edit' => 'modifier',
            'supprimer' => 'supprimer',
            'delete' => 'supprimer',
            'remove' => 'supprimer',
            'rechercher' => 'rechercher',
            'search' => 'rechercher',
            'chercher' => 'rechercher',
            'recherche' => 'rechercher',
            'find' => 'rechercher',
            'confirmer' => 'confirmer',
            'confirm' => 'confirmer',
            'oui' => 'confirmer',
            'annuler' => 'annuler',
            'cancel' => 'annuler',
            'non' => 'annuler',
            'inconnue' => 'inconnue',
            'unknown' => 'inconnue',
        ];

        return $map[$normalized] ?? 'inconnue';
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

    protected function normalizePayload(array $payload): array
    {
        $nested = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $data = array_merge($nested, array_diff_key($payload, array_flip(['action', 'entity', 'message', 'data'])));

        return [
            'action' => $this->normalizeAction((string) ($payload['action'] ?? 'inconnue')),
            'entity' => 'produit',
            'data' => $data,
            'message' => $payload['message'] ?? null,
        ];
    }
}
