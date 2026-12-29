import './bootstrap';

document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('ai-form');
    const textarea = document.getElementById('message');
    const submitButton = document.getElementById('submit-button');
    const productTableBodies = document.querySelectorAll('.product-table-body');
    const productCount = document.getElementById('product-count');
    const statusBadge = document.getElementById('status-badge');
    const exampleButtons = document.querySelectorAll('[data-example]');
    const createProductForm = document.getElementById('create-product-form');
    const searchProductForm = document.getElementById('search-product-form');
    const updateProductForm = document.getElementById('update-product-form');
    const deleteProductForm = document.getElementById('delete-product-form');
    const chatResults = document.getElementById('chat-results');

    const fetchWithTimeout = async (url, options = {}, timeoutMs = 120000) => {
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), timeoutMs);

        try {
            return await fetch(url, {
                ...options,
                cache: 'no-store',
                credentials: 'same-origin',
                signal: controller.signal,
            });
        } finally {
            clearTimeout(timeoutId);
        }
    };

    const renderProducts = (produits) => {
        if (!productTableBodies.length) {
            return;
        }

        productTableBodies.forEach((tableBody) => {
            if (!Array.isArray(produits) || produits.length === 0) {
                tableBody.innerHTML = `
                    <tr>
                        <td colspan="3" class="px-4 py-6 text-center text-sm text-slate-400">
                            Aucun produit enregistré.
                        </td>
                    </tr>
                `;
                return;
            }

            tableBody.innerHTML = produits.map((produit) => `
                <tr class="border-b border-slate-200/80 last:border-0">
                    <td class="px-4 py-3 text-sm text-slate-200">${produit.nom ?? '-'}</td>
                    <td class="px-4 py-3 text-sm text-slate-200">${Number(produit.prix ?? 0).toLocaleString('fr-FR')} FCFA</td>
                    <td class="px-4 py-3 text-sm text-slate-200">${produit.stock ?? 0}</td>
                </tr>
            `).join('');
        });

        if (productCount) {
            productCount.textContent = `${Array.isArray(produits) ? produits.length : 0} produit${(Array.isArray(produits) && produits.length > 1) ? 's' : ''}`;
        }
    };

    const loadProducts = async (search = '') => {
        try {
            const url = search ? `/api/produits?search=${encodeURIComponent(search)}` : '/api/produits';
            const response = await fetchWithTimeout(url, {
                headers: {
                    Accept: 'application/json',
                },
            }, 5000);

            if (!response.ok) {
                throw new Error('Impossible de charger les produits');
            }

            const data = await response.json();
            renderProducts(Array.isArray(data?.produits) ? data.produits : []);
        } catch (error) {
            console.error(error);
            updateStatus(error.name === 'AbortError' ? 'Temps de réponse dépassé' : 'Erreur de chargement', 'error');

            productTableBodies.forEach((tableBody) => {
                tableBody.innerHTML = `
                    <tr>
                        <td colspan="3" class="px-4 py-6 text-center text-sm text-red-500">
                            ${error.name === 'AbortError' ? 'Le serveur ne répond pas ou est indisponible.' : 'Erreur de chargement.'}
                        </td>
                    </tr>
                `;
            });
        }
    };

    const updateStatus = (message, tone = 'neutral') => {
        if (!statusBadge) {
            return;
        }

        const tones = {
            neutral: 'border-slate-200 bg-slate-100 text-slate-700',
            success: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300',
            error: 'border-red-500/30 bg-red-500/10 text-red-300',
            info: 'border-sky-500/30 bg-sky-500/10 text-sky-300',
        };

        statusBadge.className = `inline-flex items-center rounded-full border px-2.5 py-1 text-xs font-medium ${tones[tone] ?? tones.neutral}`;
        statusBadge.textContent = message;
    };

    const refreshDashboard = async () => {
        await loadProducts();
        window.setTimeout(() => {
            loadProducts();
        }, 200);
    };

    const refreshAfterSuccess = async () => {
        await refreshDashboard();
        window.setTimeout(() => {
            window.location.reload();
        }, 350);
    };

    const handleCrudResponse = async (response, successMessage) => {
        const payload = await response.json().catch(() => ({}));

        if (!response.ok) {
            const errors = payload.errors ? Object.values(payload.errors).flat().join(' ') : (payload.message || 'Erreur');
            updateStatus(errors, 'error');
            return;
        }

        if (payload.message && /aucune modification|n’a pas été appliquée|n'a pas été appliquée/i.test(payload.message)) {
            updateStatus(payload.message, 'error');
            await refreshDashboard();
            return;
        }

        updateStatus(successMessage, 'success');
        await refreshAfterSuccess();
    };

    form?.addEventListener('submit', async (event) => {
        event.preventDefault();

        const message = textarea?.value?.trim();

        if (!message) {
            updateStatus('Saisissez une demande', 'error');
            textarea?.focus();
            return;
        }

        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Traitement...';
        }

        updateStatus('Traitement en cours...', 'info');

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
            const response = await fetchWithTimeout('/ai', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken || '',
                },
                body: JSON.stringify({ message }),
            }, 120000);

            const payload = await response.json().catch(() => ({}));
            const result = payload.ia_result ?? {};
            renderChatResult(result);

            if (response.ok && result.action === 'rechercher') {
                updateStatus(result.message || 'Recherche effectuée.', 'success');
                await refreshDashboard();
            } else if (response.ok && result.needs_confirmation) {
                updateStatus(result.message || 'Confirmez la suppression.', 'info');
                textarea.value = '';
            } else if (response.ok && result.action !== 'inconnue' && result.action !== 'error' && !/données invalides|aucun identifiant|aucun produit|plusieurs produits|précisez|introuvable|annulée/i.test(result.message || '')) {
                updateStatus(result.message || 'Commande exécutée', 'success');
                await refreshAfterSuccess();
            } else {
                updateStatus(result.message || 'Erreur de traitement', 'error');
                await refreshDashboard();
            }
        } catch (error) {
            console.error(error);
            updateStatus('Erreur réseau', 'error');
            await refreshDashboard();
        } finally {
            if (submitButton) {
                submitButton.disabled = false;
                submitButton.textContent = 'Envoyer';
            }
        }
    });

    createProductForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const formData = new FormData(createProductForm);
        const payload = Object.fromEntries(formData.entries());

        const response = await fetchWithTimeout('/api/produits', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify(payload),
        }, 5000);

        await handleCrudResponse(response, 'Produit ajouté');
        createProductForm.reset();
    });

    searchProductForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const formData = new FormData(searchProductForm);
        const searchTerm = (formData.get('search') || '').toString().trim();

        const response = await fetchWithTimeout('/api/produits/search', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({ search: searchTerm }),
        }, 5000);

        const payload = await response.json().catch(() => ({}));

        if (!response.ok) {
            updateStatus(payload.message || 'Recherche impossible', 'error');
            return;
        }

        updateStatus('Recherche effectuée', 'success');
        renderProducts(Array.isArray(payload.produits) ? payload.produits : []);
        if (productCount) {
            productCount.textContent = `${payload.count ?? 0} produit${(payload.count ?? 0) > 1 ? 's' : ''}`;
        }
    });

    updateProductForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const formData = new FormData(updateProductForm);
        const nom = (formData.get('nom') || '').toString().trim();
        const nouveauNom = (formData.get('nouveau_nom') || '').toString().trim();
        const prix = (formData.get('prix') || '').toString().trim();
        const stock = (formData.get('stock') || '').toString().trim();

        if (!nom) {
            updateStatus('Renseignez le nom du produit à modifier', 'error');
            return;
        }

        const searchResponse = await fetchWithTimeout('/api/produits/search', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({ search: nom }),
        }, 5000);

        const searchPayload = await searchResponse.json().catch(() => ({}));

        if (!searchResponse.ok || !Array.isArray(searchPayload.produits) || searchPayload.produits.length === 0) {
            updateStatus('Produit introuvable avec ce nom', 'error');
            return;
        }

        const produit = searchPayload.produits[0];
        const payload = {};

        if (nouveauNom) {
            payload.nouveau_nom = nouveauNom;
        }

        if (prix) payload.prix = Number(prix);
        if (stock) payload.stock = Number(stock);

        if (Object.keys(payload).length === 0) {
            updateStatus('Aucune modification renseignée', 'error');
            return;
        }

        const response = await fetchWithTimeout(`/api/produits/${produit.id}`, {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify(payload),
        }, 5000);

        await handleCrudResponse(response, 'Produit mis à jour');
        updateProductForm.reset();
    });

    deleteProductForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const formData = new FormData(deleteProductForm);
        const nom = (formData.get('nom') || '').toString().trim();

        if (!nom) {
            updateStatus('Renseignez le nom du produit à supprimer', 'error');
            return;
        }

        const searchResponse = await fetchWithTimeout('/api/produits/search', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({ search: nom }),
        }, 5000);

        const searchPayload = await searchResponse.json().catch(() => ({}));

        if (!searchResponse.ok || !Array.isArray(searchPayload.produits) || searchPayload.produits.length === 0) {
            updateStatus('Produit introuvable avec ce nom', 'error');
            return;
        }

        const produit = searchPayload.produits[0];
        const response = await fetchWithTimeout(`/api/produits/${produit.id}`, {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
            },
        }, 5000);

        await handleCrudResponse(response, 'Produit supprimé');
        deleteProductForm.reset();
    });

    const renderChatResult = (result) => {
        if (!chatResults) {
            return;
        }

        chatResults.classList.remove('hidden');
        const message = result.message || 'Réponse du chat.';
        const produits = Array.isArray(result.data) ? result.data : [];

        if (result.action === 'rechercher') {
            if (produits.length === 0) {
                chatResults.innerHTML = `<p>${message}</p>`;
            } else {
                chatResults.innerHTML = `<p class="mb-3 font-medium">${message}</p><div class="space-y-2">${produits.map((produit) => `
                    <div class="rounded-xl border border-slate-700 px-3 py-2">
                        <span class="font-semibold">#${produit.id}</span> — ${produit.nom ?? '-'}
                        — prix : ${Number(produit.prix ?? 0).toLocaleString('fr-FR')}
                        — stock : ${produit.stock ?? 0}
                    </div>`).join('')}</div>`;
            }
        } else {
            chatResults.innerHTML = `<p>${message}</p>`;
        }
    };

    exampleButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const example = button.dataset.example;
            if (textarea) {
                textarea.value = example;
                textarea.focus();
            }
        });
    });

    loadProducts();
});
