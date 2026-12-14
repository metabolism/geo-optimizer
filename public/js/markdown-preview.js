import { copyToClipboard, escapeHtml, getPostId, onDelegate, postAjax } from './api.js';

function sanitizePreviewUrl(url) {
	const trimmed = String(url || '').trim();
	return /^(https?:|mailto:|tel:|\/|#)/i.test(trimmed) ? trimmed : '#';
}

function renderInlineMarkdown(escapedLine) {
	const codeTokens = [];
	let output = escapedLine.replace(/`([^`]+)`/g, (_, code) => {
		const token = `@@GEOCODE${codeTokens.length}@@`;
		codeTokens.push(`<code>${code}</code>`);
		return token;
	});

	output = output
		.replace(/\[([^\]]+)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/g, (_, label, href) => {
			const safeHref = escapeHtml(sanitizePreviewUrl(href));
			return `<a href="${safeHref}" target="_blank" rel="noopener noreferrer">${label}</a>`;
		})
		.replace(/(\*\*|__)(.*?)\1/g, '<strong>$2</strong>')
		.replace(/(\*|_)([^*_]+)\1/g, '<em>$2</em>')
		.replace(/~~(.*?)~~/g, '<del>$1</del>');

	codeTokens.forEach((html, index) => {
		output = output.replace(`@@GEOCODE${index}@@`, html);
	});

	return output;
}

function splitTableRow(line) {
	return line.replace(/^\||\|$/g, '').split('|').map((cell) => cell.trim());
}

export function renderVisualMarkdown(rawText) {
	const lines = String(rawText || '').split(/\r?\n/);
	const chunks = [];
	let listType = null;
	let inQuote = false;
	let inCode = false;
	let codeBuffer = [];
	let paragraphBuffer = [];

	const flushParagraph = () => {
		if (!paragraphBuffer.length) return;
		chunks.push(`<p>${renderInlineMarkdown(escapeHtml(paragraphBuffer.join(' ')))}</p>`);
		paragraphBuffer = [];
	};

	const closeList = () => {
		if (!listType) return;
		chunks.push(`</${listType}>`);
		listType = null;
	};

	const closeQuote = () => {
		if (!inQuote) return;
		chunks.push('</blockquote>');
		inQuote = false;
	};

	for (let i = 0; i < lines.length; i++) {
		const line = lines[i];
		const trimmed = line.trim();

		if (trimmed.startsWith('```')) {
			flushParagraph();
			closeList();
			closeQuote();
			if (inCode) {
				chunks.push(`<pre><code>${escapeHtml(codeBuffer.join('\n'))}</code></pre>`);
				codeBuffer = [];
			}
			inCode = !inCode;
			continue;
		}

		if (inCode) {
			codeBuffer.push(line);
			continue;
		}

		if (trimmed === '') {
			flushParagraph();
			closeList();
			closeQuote();
			continue;
		}

		if (/^(\*{3,}|-{3,}|_{3,})$/.test(trimmed)) {
			flushParagraph();
			closeList();
			closeQuote();
			chunks.push('<hr>');
			continue;
		}

		const headingMatch = trimmed.match(/^(#{1,6})\s+(.+)$/);
		if (headingMatch) {
			flushParagraph();
			closeList();
			closeQuote();
			const level = headingMatch[1].length;
			chunks.push(`<h${level}>${renderInlineMarkdown(escapeHtml(headingMatch[2]))}</h${level}>`);
			continue;
		}

		if (trimmed.startsWith('|') && i + 1 < lines.length && /^\|?[\s:|-]+\|/.test(lines[i + 1].trim())) {
			flushParagraph();
			closeList();
			closeQuote();
			const headers = splitTableRow(trimmed);
			let tableHtml = `<table><thead><tr>${headers.map((h) => `<th>${renderInlineMarkdown(escapeHtml(h))}</th>`).join('')}</tr></thead><tbody>`;
			i += 2;
			while (i < lines.length && lines[i].trim().startsWith('|')) {
				const cells = splitTableRow(lines[i].trim());
				tableHtml += `<tr>${cells.map((c) => `<td>${renderInlineMarkdown(escapeHtml(c))}</td>`).join('')}</tr>`;
				i++;
			}
			i--;
			chunks.push(`${tableHtml}</tbody></table>`);
			continue;
		}

		if (trimmed.startsWith('>')) {
			flushParagraph();
			closeList();
			if (!inQuote) {
				chunks.push('<blockquote>');
				inQuote = true;
			}
			const quoteText = trimmed.replace(/^>\s?/, '');
			if (quoteText !== '') {
				chunks.push(`<p>${renderInlineMarkdown(escapeHtml(quoteText))}</p>`);
			}
			continue;
		}

		const ulMatch = trimmed.match(/^[-*+]\s+(.+)$/);
		const olMatch = trimmed.match(/^\d+\.\s+(.+)$/);
		if (ulMatch || olMatch) {
			flushParagraph();
			closeQuote();
			const targetType = ulMatch ? 'ul' : 'ol';
			if (listType !== targetType) {
				closeList();
				listType = targetType;
				chunks.push(`<${listType}>`);
			}
			chunks.push(`<li>${renderInlineMarkdown(escapeHtml(ulMatch ? ulMatch[1] : olMatch[1]))}</li>`);
			continue;
		}

		closeList();
		closeQuote();
		paragraphBuffer.push(trimmed);
	}

	flushParagraph();
	closeList();
	closeQuote();
	if (inCode && codeBuffer.length) {
		chunks.push(`<pre><code>${escapeHtml(codeBuffer.join('\n'))}</code></pre>`);
	}

	return chunks.join('');
}

function formatAuditReport(rawText) {
	const formatInline = (str) => str
		.replace(/`([^`]+)`/g, '<code class="geo-audit-code">$1</code>')
		.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');

	let html = '';
	let inList = false;

	for (const line of escapeHtml(rawText).split(/\r?\n/)) {
		const trimmed = line.trim();
		if (!trimmed) continue;

		if (trimmed.startsWith('- ')) {
			if (!inList) {
				html += '<ul class="geo-audit-list">';
				inList = true;
			}
			html += `<li class="geo-audit-item">${formatInline(trimmed.slice(2))}</li>`;
		} else {
			if (inList) {
				html += '</ul>';
				inList = false;
			}
			html += `<div class="geo-audit-section">${formatInline(trimmed)}</div>`;
		}
	}

	if (inList) html += '</ul>';
	return html;
}

export function initMarkdownPreview() {
	document.querySelectorAll('.js-geo-markdown-render').forEach(($preview) => {
		const sourceId = $preview.dataset.source;
		const $source = sourceId ? document.getElementById(sourceId) : null;
		if ($source) {
			$preview.innerHTML = renderVisualMarkdown($source.value);
		}
	});

	onDelegate('.js-geo-copy-target', 'click', async (event, $btn) => {
		event.preventDefault();
		const $el = $btn.dataset.target ? document.getElementById($btn.dataset.target) : null;
		if (!$el) return;

		const defaultLabel = $btn.dataset.label || 'Copier';
		await copyToClipboard($el.value);
		$btn.textContent = 'Copié !';
		setTimeout(() => { $btn.textContent = defaultLabel; }, 2000);
	});

	onDelegate('.js-geo-close-audit', 'click', (event) => {
		event.preventDefault();
		document.getElementById('geo-audit-exports-result')?.classList.remove('is-visible');
	});

	onDelegate('#btn-geo-audit-exports', 'click', async (event, $btn) => {
		event.preventDefault();
		const originalLabel = $btn.dataset.origLabel || $btn.textContent.trim();
		$btn.dataset.origLabel = originalLabel;

		const postId = $btn.dataset.postId || getPostId();
		const $box = document.getElementById('geo-audit-exports-result');
		if (!$box) return;

		$btn.disabled = true;
		$btn.textContent = '⏳ Audit IA en cours...';
		$box.classList.add('is-visible');
		$box.innerHTML = '<em>Analyse comparative HTML / Markdown en cours...</em>';

		try {
			const data = await postAjax('geo_opt_validate_exports', { post_id: postId });
			if (data.report) {
				$box.innerHTML = `
					<div class="geo-audit-header">
						<strong class="geo-audit-title">📋 Résultat de l’audit HTML / Markdown</strong>
						<button type="button" class="button-link geo-audit-close js-geo-close-audit">✕ Fermer</button>
					</div>
					${formatAuditReport(data.report)}
				`;
			} else {
				$box.innerHTML = '<span class="geo-text-danger">⚠️ Aucun rapport retourné.</span>';
			}
		} catch (error) {
			$box.innerHTML = `<span class="geo-text-danger">⚠️ ${escapeHtml(error.message || 'Erreur lors de l’audit.')}</span>`;
		} finally {
			$btn.disabled = false;
			$btn.textContent = originalLabel;
		}
	});
}
