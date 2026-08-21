<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class ProduitController extends Controller
{
    public function index()
    {
        return response()->json([
            'message' => 'Liste des produits'
        ]);
    }

    public function store(Request $request)
    {
        // Logique pour créer un produit
        return response()->json([
            'message' => 'Produit créé avec succès'
        ]);
    }
}
