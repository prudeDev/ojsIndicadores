<?php

/**
 * @file plugins/generic/indicadores/pages/IndicadoresHandler.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IndicadoresHandler
 * @ingroup plugins_generic_indicadores
 *
 * @brief Public page that counts a click to a remote PDF and sends the
 *        reader on to it: /index.php/<journal>/indicadores/pdf/<galleyId>
 *
 *        Only galleys of published articles with a remote URL are served,
 *        so the page cannot be used to redirect anywhere else.
 */

import('classes.handler.Handler');
import('classes.core.Services');
import('plugins.generic.indicadores.classes.IndicadoresClicDAO');
import('plugins.generic.indicadores.classes.IndicadoresSchemaMigration');

class IndicadoresHandler extends Handler {

	public function pdf($args, $request) {
		$context = $request->getContext();
		$galleyId = isset($args[0]) ? (int) $args[0] : 0;
		if (!$context || !$galleyId) {
			$request->getDispatcher()->handle404();
		}

		$galley = DAORegistry::getDAO('ArticleGalleyDAO')->getById($galleyId);
		$url = $galley ? trim((string) $galley->getRemoteURL()) : '';
		if (!$galley || $url === '' || !preg_match('#^https?://#i', $url)) {
			$request->getDispatcher()->handle404();
		}
		$publication = Services::get('publication')->get((int) $galley->getData('publicationId'));
		$submission = $publication ? Services::get('submission')->get((int) $publication->getData('submissionId')) : null;
		if (!$submission
				|| (int) $submission->getData('contextId') !== (int) $context->getId()
				|| (int) $publication->getData('status') !== STATUS_PUBLISHED) {
			$request->getDispatcher()->handle404();
		}

		try {
			IndicadoresSchemaMigration::ensure();
			IndicadoresClicDAO::record(
				$context->getId(),
				$submission->getId(),
				$galley->getId(),
				$request->getRemoteAddr(),
				$request->getUserAgent()
			);
		} catch (Exception $e) {
			// Counting never stops the reader from getting the PDF
			error_log('indicadores: click not recorded: ' . $e->getMessage());
		}

		header('Cache-Control: no-store');
		header('X-Robots-Tag: noindex');
		$request->redirectUrl($url);
	}
}
