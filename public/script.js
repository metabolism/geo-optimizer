import { initGeneration } from './js/generation.js';
import { initMarkdownPreview } from './js/markdown-preview.js';
import { initConnectionCheck } from './js/settings.js';
import { initVectorSync } from './js/vector-sync.js';

function bootGeoOptimizer() {
	initMarkdownPreview();
	initConnectionCheck();
	initGeneration();
	initVectorSync();
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', bootGeoOptimizer);
} else {
	bootGeoOptimizer();
}
