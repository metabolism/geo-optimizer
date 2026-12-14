import { postAjax } from './api.js';

export async function initConnectionCheck() {
	const $statusBadge = document.getElementById('geo-llm-status-badge');
	if (!$statusBadge?.classList.contains('is-checking')) {
		return;
	}

	try {
		const data = await postAjax('geo_opt_check_connection');
		$statusBadge.classList.remove('is-checking', 'is-error', 'is-warning');
		$statusBadge.classList.add('is-configured');
		$statusBadge.title = data.message || 'Connexion active';
		$statusBadge.textContent = `Connecté à ${data.provider}`;
	} catch (error) {
		$statusBadge.classList.remove('is-checking', 'is-configured');
		$statusBadge.classList.add('is-error');
		$statusBadge.title = error.message || 'Échec de connexion';
		$statusBadge.textContent = 'Erreur Provider';
	}
}
