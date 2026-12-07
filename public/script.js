(function ($) {

	function handleVectorSync() {

		$(document).on('click', '#btn-geo-sync-single', function (e) {
			e.preventDefault();

			const $btn = $(this);
			const postId = geo_optimizer.post_id || $('#post_ID').val();
			if (!postId) return;

			$btn.prop('disabled', true).text('Synchro...');

			$.ajax({
				url: geo_optimizer.ajax_url,
				method: 'POST',
				dataType: 'json',
				data: {
					action: 'geo_opt_vector_batch',
					nonce: geo_optimizer.nonce,
					ids: [postId],
					force: 1
				},
				success: function (res) {
					if (res.success && (!res.data.errors || !res.data.errors.length)) {
						window.location.reload();
					} else {
						const err = (res.data && res.data.errors && res.data.errors[0]) || 'Erreur lors de la synchronisation.';
						alert(err);
						$btn.prop('disabled', false).text('Synchroniser');
					}
				},
				error: function () {
					alert('Erreur réseau lors de la synchronisation.');
					$btn.prop('disabled', false).text('Synchroniser');
				}
			});
		});

		// 1. Envoi par lots vers S3
		$(document).on('click', '.js-geo-vector-sync', async function (e) {
			e.preventDefault();

			const ids = $(this).data('ids') || [];
			const force = $(this).data('force') ? 1 : 0;
			const needConfirm = $(this).data('confirm') ? true : false;

			if (!ids.length) return;

			if (needConfirm && !confirm('⚠️ Attention : ré-écrire tout le corpus sur S3 forcera Bedrock à re-vectoriser toutes les pages (~30 min à cause des quotas Cohere Embed v4).\n\nContinuer malgré tout ?')) {
				return;
			}

			$('.js-geo-vector-sync').prop('disabled', true);
			$('#geo-vector-progress-box').show();
			const $bar = $('#geo-vector-progress-bar').css('width', '0%');
			const $counter = $('#geo-vector-progress-counter');
			const $label = $('#geo-vector-progress-label').text('Synchronisation S3 en cours...');
			const $errors = $('#geo-vector-progress-errors').empty();

			const batchSize = 10;
			let processed = 0;
			let totalIndexed = 0;

			for (let i = 0; i < ids.length; i += batchSize) {
				const batch = ids.slice(i, i + batchSize);
				const isLast = (i + batchSize) >= ids.length ? 1 : 0;

				try {
					const res = await $.ajax({
						url: geo_optimizer.ajax_url,
						method: 'POST',
						dataType: 'json',
						data: {
							action: 'geo_opt_vector_batch',
							nonce: geo_optimizer.nonce,
							ids: batch,
							force: force,
							is_last: isLast
						}
					});

					if (res.success) {
						totalIndexed += (res.data.indexed || 0);
						if (res.data.errors && res.data.errors.length) {
							res.data.errors.forEach(err => $errors.append($('<div>').text('⚠️ ' + err)));
						}
					} else {
						$errors.append($('<div>').text('⚠️ ' + ((res.data && res.data.message) || 'Erreur lot')));
					}
				} catch (err) {
					$errors.append($('<div>').text('⚠️ Erreur réseau sur le lot ' + (Math.floor(i / batchSize) + 1)));
				}

				processed += batch.length;
				$bar.css('width', Math.min(100, Math.round((processed / ids.length) * 100)) + '%');
				$counter.text(processed + ' / ' + ids.length + ' (' + totalIndexed + ' envoyées sur S3)');
			}

			$label.text('✅ Dépôt S3 terminé (' + totalIndexed + ' pages mises à jour). Synchronisation KB programmée.');
			setTimeout(() => window.location.reload(), 1500);
		});

		// 2. Actualisation du statut du dernier Ingestion Job + compteur de docs KB
		function refreshIngestionStatus(countDocs = false) {
			const $btn = $('#btn-geo-refresh-job').prop('disabled', true);
			$.post(geo_optimizer.ajax_url, {
				action: 'geo_opt_ingestion_status',
				nonce: geo_optimizer.nonce,
				count_docs: countDocs ? 1 : 0
			}, function (res) {
				$btn.prop('disabled', false);
				if (!res.success) {
					alert((res.data && res.data.message) || 'Erreur AWS');
					return;
				}
				const job = res.data.job;
				if (job) {
					const failColor = job.failed > 0 ? '#d63638' : '#00a32a';
					let html = '<strong>Dernier Job (<code>' + job.id + '</code>) :</strong> '
						+ 'Statut <code>' + job.status + '</code> — '
						+ 'Scannés : ' + job.scanned + ' | '
						+ 'Nouveaux : ' + job.indexed_new + ' | '
						+ 'Modifiés : ' + job.indexed_modified + ' | '
						+ 'Supprimés : ' + job.deleted + ' | '
						+ '<strong style="color:' + failColor + ';">En échec : ' + job.failed + '</strong>';

					if (job.failed > 0) {
						html += '<div style="color:#d63638; margin-top:6px;">⚠️ Attention : ' + job.failed + ' document(s) en échec malgré la fin du job. Vérifiez les logs Bedrock.</div>';
					}
					if (job.failure_reasons && job.failure_reasons.length) {
						html += '<div style="color:#d63638; margin-top:4px;">' + job.failure_reasons.join(' / ') + '</div>';
					}
					$('#geo-job-details').html(html);

					// Polling auto toutes les 10s tant que le job est IN_PROGRESS ou STARTING
					if (job.status === 'IN_PROGRESS' || job.status === 'STARTING') {
						setTimeout(() => refreshIngestionStatus(false), 10000);
					}
				}
				if (res.data.doc_count !== null && res.data.doc_count !== undefined) {
					$('#geo-kb-doc-counter').html('📊 Total actuellement indexé dans la Knowledge Base : <strong>' + res.data.doc_count + ' documents</strong>.');
				}
			});
		}

		$(document).on('click', '#btn-geo-refresh-job', function (e) {
			e.preventDefault();
			refreshIngestionStatus(true);
		});

		// 3. Lancement manuel de StartIngestionJob
		$(document).on('click', '#btn-geo-trigger-ingestion', function (e) {
			e.preventDefault();
			const $btn = $(this).prop('disabled', true).text('Démarrage...');
			$.post(geo_optimizer.ajax_url, {
				action: 'geo_opt_start_ingestion',
				nonce: geo_optimizer.nonce
			}, function (res) {
				$btn.prop('disabled', false).text('Synchroniser l\'index KB');
				if (!res.success) {
					alert('Erreur : ' + ((res.data && res.data.message) || 'Impossible de lancer le job.'));
					return;
				}
				if (!res.data.started && res.data.reason === 'already_running') {
					alert('Un job d\'ingestion est déjà en cours sur Bedrock (' + res.data.job.status + '). Patientez quelques minutes.');
				}
				refreshIngestionStatus(false);
			});
		});

		// 4. Purge intégrale de S3 (pages/*) + lancement automatique du StartIngestionJob de nettoyage
		$(document).on('click', '#btn-geo-vector-purge', async function (e) {
			e.preventDefault();

			if (!confirm('⚠️ Attention : tous les fichiers présents dans le dossier S3 pages/ vont être supprimés et la Knowledge Base sera vidée (y compris les anciens documents).\n\nConfirmer la remise à zéro complète ?')) {
				return;
			}

			$('.js-geo-vector-sync, #btn-geo-vector-purge, #btn-geo-trigger-ingestion').prop('disabled', true);
			$('#geo-vector-progress-box').show();
			const $bar = $('#geo-vector-progress-bar').css({ width: '20%', background: '#d63638' });
			const $counter = $('#geo-vector-progress-counter').text('0 fichier supprimé');
			const $label = $('#geo-vector-progress-label').text('Suppression des fichiers S3 en cours...');
			const $errors = $('#geo-vector-progress-errors').empty();

			let nextToken = '';
			let totalDeleted = 0;

			do {
				try {
					const res = await $.ajax({
						url: geo_optimizer.ajax_url,
						method: 'POST',
						dataType: 'json',
						data: {
							action: 'geo_opt_vector_purge',
							nonce: geo_optimizer.nonce,
							next_token: nextToken
						}
					});

					if (!res.success) {
						$errors.append($('<div>').text('⚠️ ' + ((res.data && res.data.message) || 'Erreur lors de la purge.')));
						break;
					}

					totalDeleted += (res.data.deleted || 0);
					nextToken = res.data.next_token || '';
					$counter.text(totalDeleted + ' fichiers S3 supprimés');
					$bar.css('width', nextToken ? '65%' : '100%');
				} catch (xhr) {
					const msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Erreur réseau lors de la purge.';
					$errors.append($('<div>').text('⚠️ ' + msg));
					break;
				}
			} while (nextToken);

			if (!$errors.children().length) {
				$label.text('✅ S3 vidé (' + totalDeleted + ' fichiers supprimés) et synchronisation Bedrock démarrée. Rechargement...');
				setTimeout(() => window.location.reload(), 1500);
			} else {
				$('.js-geo-vector-sync, #btn-geo-vector-purge, #btn-geo-trigger-ingestion').prop('disabled', false);
			}
		});
	}

	function checkConnection() {

		const $statusBadge = $('#geo-llm-status-badge.is-checking');

		if ( !$statusBadge.length )
			return;

		$.ajax({
			url: geo_optimizer.ajax_url,
			method: 'POST',
			dataType: 'json',
			data: {
				action: 'geo_opt_check_connection',
				nonce: geo_optimizer.nonce
			},
			success: function (response) {
				if (response.success) {
					$statusBadge
						.removeClass('is-checking is-error is-warning')
						.addClass('is-configured')
						.attr('title', response.data.message || 'Connexion active')
						.html('Connecté à '+response.data.provider);
				} else {
					const errMsg = (response.data && response.data.message) ? response.data.message : 'Échec de connexion';
					$statusBadge
						.removeClass('is-checking is-configured')
						.addClass('is-error')
						.attr('title', errMsg)
						.html('Erreur Provider');
				}
			},
			error: function (xhr, status, error) {
				$statusBadge
					.removeClass('is-checking is-configured')
					.addClass('is-error')
					.attr('title', 'Erreur réseau ou réponse invalide : ' + error)
					.html('Erreur réseau');
			}
		});
	}

	function handleGeneration() {

		/* ==========================================================================
           1. SÉLECTIONS D'ÉLÉMENTS DU DOM (METABOX)
           ========================================================================== */
		const $btnGenerate       = $('#btn-geo-trigger-generation');
		const $spinner           = $('#geo-generation-spinner');
		const $customPrompt      = $('#geo_custom_prompt');
		const $optimizeSEO       = $('#geo_update_seo_meta');
		const $rewriteBlocs      = $('#geo_update_rewrite_blocs');
		const $btnValidateReview = $('#btn-geo-validate-review');

		// Sécurité : Vérifier que l'objet global geoOptData est bien injecté
		if (typeof geo_optimizer === 'undefined')
			return;

		/* ==========================================================================
	   2. DÉCLENCHEMENT DE LA GÉNÉRATION (RAG / BEDROCK)
	   ========================================================================== */
		$btnGenerate.on('click', function (e) {
			e.preventDefault();

			// Récupération de l'ID du post (soit via geoOptData, soit via le champ natif WP)
			const postId = geo_optimizer.post_id || $('#post_ID').val();
			const customInstruction = $customPrompt.val() ? $customPrompt.val().trim() : '';

			if (!postId) {
				alert('Impossible d\'identifier le post en cours d\'édition.');
				return;
			}

			// UI : Passage en état chargement
			$btnGenerate.prop('disabled', true);
			$spinner.show();

			$.ajax({
				url: geo_optimizer.ajax_url,
				method: 'POST',
				dataType: 'json',
				data: {
					action: 'geo_opt_generate',
					nonce: geo_optimizer.nonce,
					post_id: postId,
					custom_instruction: customInstruction,
					update_seo_meta: $optimizeSEO.is(':checked'),
					rewrite_blocs: $rewriteBlocs.is(':checked')
				},
				success: function (response) {
					$btnGenerate.prop('disabled', false);
					$spinner.hide();

					if (response.success) {
						window.location.reload();
					} else {
						const errMsg = (response.data && response.data.message)
							? response.data.message
							: (response.data || 'Erreur inconnue lors de la génération.');
						alert('Échec de la génération : ' + errMsg);
					}
				},
				error: function (xhr, status, error) {
					$btnGenerate.prop('disabled', false);
					$spinner.hide();

					const errMsg = (xhr.responseJSON && xhr.responseJSON.data.message)
						? xhr.responseJSON.data.message
						: (error || 'Erreur inconnue lors de la génération.');

					alert('Erreur réseau ou réponse serveur invalide : ' + errMsg);
				}
			});
		});

		$btnValidateReview.on('click', function (e) {

			e.preventDefault();

			// Récupération de l'ID du post (soit via geoOptData, soit via le champ natif WP)
			const postId = geo_optimizer.post_id || $('#post_ID').val();

			if (!postId) {
				alert('Impossible d\'identifier le post en cours d\'édition.');
				return;
			}

			// UI : Passage en état chargement
			$btnValidateReview.prop('disabled', true).addClass('updating-message');
			$spinner.show();

			$.ajax({
				url: geo_optimizer.ajax_url,
				method: 'POST',
				dataType: 'json',
				data: {
					action: 'geo_opt_validate',
					nonce: geo_optimizer.nonce,
					post_id: postId
				},
				success: function (response) {

					$btnValidateReview.prop('disabled', false).removeClass('updating-message');
					$spinner.hide();

					if (response.success) {
						window.location.reload();
					} else {
						const errMsg = (response.data && response.data.message)
							? response.data.message
							: (response.data || 'Erreur inconnue lors de la génération.');
						alert('Échec de la génération : ' + errMsg);
					}
				},
				error: function (xhr, status, error) {
					$btnValidateReview.prop('disabled', false).removeClass('updating-message');
					$spinner.hide();
					alert('Erreur réseau ou réponse serveur invalide : ' + error);
				}
			});
		});
	}

	function handleBlockClick(){

		$(document).on('click', '[data-target-block]', function (e) {
			e.preventDefault();

			if (!window.wp || !wp.data || !wp.data.select('core/block-editor')) {
				return;
			}

			const targetBlockName = $(this).data('target-block');
			if (!targetBlockName) {
				return;
			}

			const { getBlocks } = wp.data.select('core/block-editor');
			const { selectBlock } = wp.data.dispatch('core/block-editor');

			// Recherche récursive du bloc dans l'arbre Gutenberg
			function findTargetClientId(blocks) {
				for (let i = 0; i < blocks.length; i++) {
					if (blocks[i].name === targetBlockName) {
						return blocks[i].clientId;
					}
					if (blocks[i].innerBlocks && blocks[i].innerBlocks.length > 0) {
						const found = findTargetClientId(blocks[i].innerBlocks);
						if (found) return found;
					}
				}
				return null;
			}

			const targetClientId = findTargetClientId(getBlocks());

			if (targetClientId) {
				// 1. Sélectionne le bloc dans Gutenberg (affiche son interface et sa toolbar)
				selectBlock(targetClientId);

				// 2. Défilement fluide jusqu'à l'élément dans l'éditeur
				setTimeout(function () {
					const blockElement = document.getElementById('block-' + targetClientId);
					if (blockElement) {
						blockElement.scrollIntoView({
							behavior: 'smooth',
							block: 'center'
						});
					}
				}, 50);
			} else {
				alert('Le bloc n\'a pas été trouvé sur la page courante.');
			}
		});
	}

	$(document).ready(function() {

		checkConnection();
		handleGeneration();
		handleBlockClick();
		handleVectorSync();
	});
})(jQuery);
