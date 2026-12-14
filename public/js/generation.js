import { getConfig, getPostId, onDelegate, postAjax, setProgressWidth } from './api.js';

function startGenerationProgress($spinner, $bar, $label) {
	const estimatedSec = Math.max(2, Number(getConfig()?.avg_generation_seconds) || 15);
	const startTime = Date.now();

	$spinner?.classList.add('is-visible');
	setProgressWidth($bar, 2);
	if ($label) $label.textContent = `Analyse IA en cours... 0s / ~${Math.round(estimatedSec)}s`;

	return setInterval(() => {
		const elapsedSec = (Date.now() - startTime) / 1000;
		const percent = elapsedSec <= estimatedSec
			? 2 + 90 * (1 - Math.pow(1 - elapsedSec / estimatedSec, 2))
			: 92 + 5 * (1 - Math.exp(-(elapsedSec - estimatedSec) / Math.max(estimatedSec, 5)));

		setProgressWidth($bar, Math.min(97, Math.round(percent)));
		if ($label) {
			$label.textContent = `Analyse IA en cours... ${Math.floor(elapsedSec)}s / ~${Math.round(estimatedSec)}s`;
		}
	}, 250);
}

function stopGenerationProgress(timerId, $spinner, $bar, $label, isSuccess) {
	if (timerId) clearInterval(timerId);

	if (isSuccess) {
		setProgressWidth($bar, 100);
		if ($label) $label.textContent = 'Terminé ! Rechargement...';
	} else {
		setProgressWidth($bar, 0);
		$spinner?.classList.remove('is-visible');
	}
}

function findBlockClientId(blocks, targetBlockName) {
	for (const block of blocks) {
		if (block.name === targetBlockName) return block.clientId;
		if (block.innerBlocks?.length) {
			const nested = findBlockClientId(block.innerBlocks, targetBlockName);
			if (nested) return nested;
		}
	}
	return null;
}

export function initGeneration() {
	if (!getConfig()) return;

	const $btnGenerate = document.getElementById('btn-geo-trigger-generation');
	const $spinner = document.getElementById('geo-generation-spinner');
	const $genBar = document.getElementById('geo-generation-progress-bar');
	const $genStatusLabel = document.getElementById('geo-generation-status-label');
	const $customPrompt = document.getElementById('geo_custom_prompt');
	const $optimizeSeo = document.getElementById('geo_update_seo_meta');
	const $rewriteBlocs = document.getElementById('geo_update_rewrite_blocs');
	const $includeLlmsTxt = document.getElementById('geo_include_llmstxt');
	const $btnValidate = document.getElementById('btn-geo-validate-review');

	$includeLlmsTxt?.addEventListener('change', async () => {
		const postId = getPostId();
		if (!postId) return;

		const checked = $includeLlmsTxt.checked;
		$includeLlmsTxt.disabled = true;

		try {
			await postAjax('geo_opt_toggle_llmstxt', { post_id: postId, include: checked ? 1 : 0 });
		} catch (error) {
			$includeLlmsTxt.checked = !checked;
			alert(error.message || 'Erreur lors de l\'enregistrement de l\'option llms.txt.');
		} finally {
			$includeLlmsTxt.disabled = false;
		}
	});

	$btnGenerate?.addEventListener('click', async (event) => {
		event.preventDefault();
		const postId = getPostId();
		if (!postId) {
			alert('Impossible d\'identifier le post en cours d\'édition.');
			return;
		}

		$btnGenerate.disabled = true;
		const progressTimer = startGenerationProgress($spinner, $genBar, $genStatusLabel);

		try {
			await postAjax('geo_opt_generate', {
				post_id: postId,
				custom_instruction: $customPrompt?.value.trim() || '',
				update_seo_meta: Boolean($optimizeSeo?.checked),
				rewrite_blocs: Boolean($rewriteBlocs?.checked),
			});
			stopGenerationProgress(progressTimer, $spinner, $genBar, $genStatusLabel, true);
			window.location.reload();
		} catch (error) {
			stopGenerationProgress(progressTimer, $spinner, $genBar, $genStatusLabel, false);
			alert(`Échec de la génération : ${error.message}`);
		} finally {
			$btnGenerate.disabled = false;
		}
	});

	$btnValidate?.addEventListener('click', async (event) => {
		event.preventDefault();
		const postId = getPostId();
		if (!postId) {
			alert('Impossible d\'identifier le post en cours d\'édition.');
			return;
		}

		$btnValidate.disabled = true;
		$btnValidate.classList.add('updating-message');
		$spinner?.classList.add('is-visible');

		try {
			await postAjax('geo_opt_validate', { post_id: postId });
			window.location.reload();
		} catch (error) {
			alert(`Échec de la validation : ${error.message}`);
		} finally {
			$btnValidate.disabled = false;
			$btnValidate.classList.remove('updating-message');
			$spinner?.classList.remove('is-visible');
		}
	});

	onDelegate('[data-target-block]', 'click', (event, $link) => {
		event.preventDefault();
		const editor = window.wp?.data?.select?.('core/block-editor');
		const targetBlockName = $link.dataset.targetBlock;
		if (!editor || !targetBlockName) return;

		const targetClientId = findBlockClientId(editor.getBlocks(), targetBlockName);
		if (!targetClientId) {
			alert('Le bloc n\'a pas été trouvé sur la page courante.');
			return;
		}

		window.wp.data.dispatch('core/block-editor').selectBlock(targetClientId);
		setTimeout(() => {
			document.getElementById(`block-${targetClientId}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
		}, 50);
	});
}
