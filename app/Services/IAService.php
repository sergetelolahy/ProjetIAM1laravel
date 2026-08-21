<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class IAService
{
    public function process(string $message): ?array
    {
        $response = Http::post('http://localhost:11434/api/chat', [
            'model' => 'qwen2.5:7b',

            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'Tu es un assistant de gestion de base de données.

Les actions possibles sont :
create, update, delete, search.

L entité possible est produit.

Pour create :
data contient nom, prix et stock.

Réponds uniquement avec le JSON demandé.'
                ],
                [
                    'role' => 'user',
                    'content' => $message
                ]
            ],

            'format' => [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'enum' => ['create', 'update', 'delete', 'search']
                    ],
                    'entity' => [
                        'type' => 'string',
                        'enum' => ['produit']
                    ],
                    'data' => [
                        'type' => 'object',
                        'properties' => [
                            'nom' => ['type' => 'string'],
                            'prix' => ['type' => 'number'],
                            'stock' => ['type' => 'integer']
                        ]
                    ]
                ],
                'required' => ['action', 'entity', 'data']
            ],

            'stream' => false
        ]);

        $content = $response->json('message.content');

        return json_decode($content, true);
    }
}