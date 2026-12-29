<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>IA Produits</title>
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet" />
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <meta name="csrf-token" content="{{ csrf_token() }}">
    </head>
    <body class="min-h-screen bg-slate-950 text-slate-100">
        <div class="absolute inset-0 bg-[radial-gradient(circle_at_top,_rgba(34,211,238,0.18),transparent_35%),radial-gradient(circle_at_bottom_right,_rgba(168,85,247,0.24),transparent_30%)]"></div>

        <div class="relative mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-8">
            <header class="mb-8 flex flex-col gap-5 rounded-3xl border border-white/10 bg-white/5 p-5 shadow-2xl shadow-slate-950/30 backdrop-blur md:flex-row md:items-center md:justify-between">
                <div>
                    <p class="text-xs uppercase tracking-[0.3em] text-cyan-300">Dashboard IA</p>
                    <h1 class="mt-2 text-3xl font-semibold text-white">Gestion intelligente des produits</h1>
                </div>
                <div id="status-badge" class="inline-flex items-center rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1 text-xs font-medium text-emerald-300">
                    Prêt
                </div>
            </header>

            <main class="grid gap-6 lg:grid-cols-[1.2fr_0.8fr]">
                <section class="rounded-3xl border border-white/10 bg-slate-900/80 p-6 shadow-xl shadow-slate-950/30">
                    <div class="mb-5 flex items-center justify-between">
                        <h2 class="text-xl font-semibold text-white">Commande naturelle</h2>
                        <span class="rounded-full border border-cyan-500/30 bg-cyan-500/10 px-2.5 py-1 text-xs uppercase tracking-[0.18em] text-cyan-300">Ollama</span>
                    </div>

                    <form id="ai-form" class="space-y-5">
                        <label for="message" class="block text-sm font-medium text-slate-200">Votre demande</label>
                        <textarea
                            id="message"
                            rows="5"
                            class="w-full rounded-2xl border border-slate-700 bg-slate-950/80 px-4 py-3 text-sm text-slate-100 placeholder:text-slate-500 focus:border-cyan-400 focus:outline-none focus:ring-2 focus:ring-cyan-500/20"
                            placeholder="Exemple : Ajoute un produit Dell à 2500000 avec un stock de 5"
                        ></textarea>

                        <div class="flex flex-wrap gap-3">
                            <button type="button" data-example="Ajoute un produit Dell à 2500000 avec un stock de 5" class="rounded-full border border-slate-700 bg-slate-800 px-3 py-2 text-xs font-medium text-slate-200 transition hover:border-cyan-400 hover:text-white">Ajouter</button>
                            <button type="button" data-example="Cherche les produits avec le nom Dell" class="rounded-full border border-slate-700 bg-slate-800 px-3 py-2 text-xs font-medium text-slate-200 transition hover:border-cyan-400 hover:text-white">Chercher</button>
                            <button type="button" data-example="Modifie le produit Dell et mets le prix à 2700000" class="rounded-full border border-slate-700 bg-slate-800 px-3 py-2 text-xs font-medium text-slate-200 transition hover:border-cyan-400 hover:text-white">Modifier</button>
                            <button type="button" data-example="Supprime le produit Dell" class="rounded-full border border-slate-700 bg-slate-800 px-3 py-2 text-xs font-medium text-slate-200 transition hover:border-cyan-400 hover:text-white">Supprimer</button>
                        </div>

                        <div class="flex items-center justify-end">
                            <button id="submit-button" type="submit" class="inline-flex items-center justify-center rounded-2xl bg-gradient-to-r from-cyan-500 to-violet-500 px-5 py-3 text-sm font-semibold text-white shadow-lg shadow-cyan-500/20 transition hover:opacity-95">
                                Envoyer
                            </button>
                        </div>
                    </form>

                    <div id="chat-results" class="hidden rounded-2xl border border-slate-700 bg-slate-950/60 p-4 text-sm text-slate-200" aria-live="polite"></div>
                </section>

                <aside class="rounded-3xl border border-white/10 bg-slate-900/80 p-6 shadow-xl shadow-slate-950/30">
                    <div class="mb-4 flex items-center justify-between">
                        <h2 class="text-xl font-semibold text-white">Produits</h2>
                        <span id="product-count" class="rounded-full border border-slate-700 bg-slate-800 px-2.5 py-1 text-xs text-slate-300">0 produit</span>
                    </div>

                    <div class="overflow-hidden rounded-2xl border border-slate-700">
                        <table class="min-w-full divide-y divide-slate-700 text-left">
                            <thead class="bg-slate-800/60 text-xs uppercase tracking-[0.2em] text-slate-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Nom</th>
                                    <th class="px-4 py-3 font-medium">Prix</th>
                                    <th class="px-4 py-3 font-medium">Stock</th>
                                </tr>
                            </thead>
                            <tbody id="product-table-body-top" class="product-table-body divide-y divide-slate-800 bg-slate-950/40 text-slate-100">
                                <tr>
                                    <td colspan="4" class="px-4 py-6 text-center text-sm text-slate-400">Chargement...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </aside>
            </main>

            <section class="mt-8 grid gap-6 lg:grid-cols-2">
                <div class="rounded-3xl border border-white/10 bg-slate-900/80 p-6 shadow-xl shadow-slate-950/30">
                    <div class="mb-5 flex items-center justify-between">
                        <h2 class="text-xl font-semibold text-white">Actions rapides</h2>
                        <span class="rounded-full border border-violet-500/30 bg-violet-500/10 px-2.5 py-1 text-xs uppercase tracking-[0.18em] text-violet-300">CRUD</span>
                    </div>

                    <div class="space-y-5">
                        <form id="create-product-form" class="rounded-2xl border border-slate-700 bg-slate-950/40 p-4">
                            <h3 class="mb-4 text-sm font-semibold uppercase tracking-[0.2em] text-cyan-300">Créer</h3>
                            <div class="grid gap-3 md:grid-cols-3">
                                <input name="nom" type="text" placeholder="Nom" class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-cyan-400 focus:outline-none">
                                <input name="prix" type="number" step="0.01" min="0" placeholder="Prix" class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-cyan-400 focus:outline-none">
                                <input name="stock" type="number" min="0" placeholder="Stock" class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-cyan-400 focus:outline-none">
                            </div>
                            <div class="mt-4 flex justify-end">
                                <button type="submit" class="rounded-xl bg-cyan-500 px-4 py-2 text-sm font-semibold text-slate-950 transition hover:bg-cyan-400">Ajouter</button>
                            </div>
                        </form>

                        <form id="search-product-form" class="rounded-2xl border border-slate-700 bg-slate-950/40 p-4">
                            <h3 class="mb-4 text-sm font-semibold uppercase tracking-[0.2em] text-emerald-300">Recherche</h3>
                            <div class="flex gap-3">
                                <input name="search" type="text" placeholder="Rechercher un nom" class="flex-1 rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-emerald-400 focus:outline-none">
                                <button type="submit" class="rounded-xl bg-emerald-500 px-4 py-2 text-sm font-semibold text-slate-950 transition hover:bg-emerald-400">Chercher</button>
                            </div>
                        </form>

                        <form id="update-product-form" class="rounded-2xl border border-slate-700 bg-slate-950/40 p-4">
                            <h3 class="mb-4 text-sm font-semibold uppercase tracking-[0.2em] text-amber-300">Modifier</h3>
                            <div class="grid gap-3 md:grid-cols-4">
                                <input name="nom" type="text" placeholder="Nom du produit" class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-amber-400 focus:outline-none">
                                <input name="nouveau_nom" type="text" placeholder="Nouveau nom" class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-amber-400 focus:outline-none">
                                <input name="prix" type="number" step="0.01" min="0" placeholder="Nouveau prix" class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-amber-400 focus:outline-none">
                                <input name="stock" type="number" min="0" placeholder="Nouveau stock" class="rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-amber-400 focus:outline-none">
                            </div>
                            <div class="mt-4 flex justify-end">
                                <button type="submit" class="rounded-xl bg-amber-500 px-4 py-2 text-sm font-semibold text-slate-950 transition hover:bg-amber-400">Mettre à jour</button>
                            </div>
                        </form>

                        <form id="delete-product-form" class="rounded-2xl border border-slate-700 bg-slate-950/40 p-4">
                            <h3 class="mb-4 text-sm font-semibold uppercase tracking-[0.2em] text-rose-300">Supprimer</h3>
                            <div class="flex gap-3">
                                <input name="nom" type="text" placeholder="Nom du produit" class="flex-1 rounded-xl border border-slate-700 bg-slate-900 px-3 py-2 text-sm text-white placeholder:text-slate-500 focus:border-rose-400 focus:outline-none">
                                <button type="submit" class="rounded-xl bg-rose-500 px-4 py-2 text-sm font-semibold text-white transition hover:bg-rose-400">Supprimer</button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="rounded-3xl border border-white/10 bg-slate-900/80 p-6 shadow-xl shadow-slate-950/30">
                    <div class="mb-4 flex items-center justify-between">
                        <h2 class="text-xl font-semibold text-white">Produits</h2>
                        <span class="text-xs uppercase tracking-[0.2em] text-slate-400">Stock</span>
                    </div>

                    <div class="overflow-hidden rounded-2xl border border-slate-700">
                        <table class="min-w-full divide-y divide-slate-700 text-left">
                            <thead class="bg-slate-800/60 text-xs uppercase tracking-[0.2em] text-slate-400">
                                <tr>
                                    <th class="px-4 py-3 font-medium">Nom</th>
                                    <th class="px-4 py-3 font-medium">Prix</th>
                                    <th class="px-4 py-3 font-medium">Stock</th>
                                </tr>
                            </thead>
                            <tbody id="product-table-body-bottom" class="product-table-body divide-y divide-slate-800 bg-slate-950/40 text-slate-100">
                                <tr>
                                    <td colspan="4" class="px-4 py-6 text-center text-sm text-slate-400">Chargement...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </div>
    </body>
</html>
