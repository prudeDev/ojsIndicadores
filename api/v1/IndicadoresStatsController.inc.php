<?php

/**
 * @file plugins/generic/indicadores/api/v1/IndicadoresStatsController.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IndicadoresStatsController
 * @ingroup plugins_generic_indicadores
 *
 * @brief Usage of the articles and COUNTER reports, for the backoffice.
 *
 *        Authorization (manager role + journal) is enforced by the core
 *        stats handler before any method runs.
 */

import('classes.core.Services');
import('plugins.generic.indicadores.classes.IndicadoresArticles');
import('plugins.generic.indicadores.classes.IndicadoresSchemaMigration');
import('plugins.generic.indicadores.classes.IndicadoresStats');
import('plugins.generic.indicadores.classes.counter.IndicadoresCounterReport');
import('plugins.generic.indicadores.classes.lib.IndicadoresApiResponse');

class IndicadoresStatsController {

	/** @var IndicadoresPlugin */
	protected $plugin;

	public function __construct($plugin) {
		$this->plugin = $plugin;
	}

	/**
	 * GET /stats/publications/indicadores/articles?desde=YYYY-MM&hasta=YYYY-MM&count=&offset=&searchPhrase=&issueId=
	 *
	 * Published articles with their totals in the period.
	 */
	public function indicadoresArticles($slimRequest, $response, $args) {
		$request = Application::get()->getRequest();
		$context = $request->getContext();
		IndicadoresSchemaMigration::ensure();

		$period = $this->period($slimRequest);
		if (!$period) return $this->badPeriod($response);
		list($from, $to) = $period;

		$count = min(100, max(1, (int) ($slimRequest->getQueryParam('count') ?: 20)));
		$offset = max(0, (int) $slimRequest->getQueryParam('offset'));
		list($submissions, $total) = IndicadoresArticles::published($context->getId(), $count, $offset, $slimRequest->getQueryParam('searchPhrase'), $slimRequest->getQueryParam('issueId'));

		$ids = array();
		foreach ($submissions as $submission) $ids[] = (int) $submission->getId();
		$usage = $ids ? IndicadoresStats::usage($context->getId(), $from, $to, $ids) : array();

		$items = array();
		foreach ($submissions as $submission) {
			$id = (int) $submission->getId();
			$publication = $submission->getCurrentPublication();
			$items[] = array(
				'submissionId' => $id,
				'title' => $publication->getLocalizedFullTitle(),
				'doi' => $publication->getStoredPubId('doi') ?: null,
				'datePublished' => $publication->getData('datePublished'),
				'issueId' => $publication->getData('issueId') ? (int) $publication->getData('issueId') : null,
				'totals' => IndicadoresStats::totals(isset($usage[$id]) ? $usage[$id] : IndicadoresStats::emptyUsage()),
			);
		}

		return $response->withJson(array(
			'desde' => $this->iso($from),
			'hasta' => $this->iso($to),
			'items' => $items,
			'itemsMax' => $total,
		), 200);
	}

	/**
	 * GET /stats/publications/indicadores/articles/{submissionId}?desde=&hasta=
	 *
	 * One article: totals, month by month, and usage of each galley.
	 */
	public function indicadoresArticle($slimRequest, $response, $args) {
		$request = Application::get()->getRequest();
		$context = $request->getContext();
		IndicadoresSchemaMigration::ensure();

		$submission = Services::get('submission')->get((int) $args['submissionId']);
		if (!$submission || (int) $submission->getData('contextId') !== (int) $context->getId()) {
			return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
		}
		$period = $this->period($slimRequest);
		if (!$period) return $this->badPeriod($response);
		list($from, $to) = $period;

		$usage = IndicadoresStats::usage($context->getId(), $from, $to, array($submission->getId()));
		$usage = isset($usage[$submission->getId()]) ? $usage[$submission->getId()] : IndicadoresStats::emptyUsage();
		$article = IndicadoresArticles::describe($submission, $request);

		foreach ($article['galleys'] as &$galley) {
			$byMonth = isset($usage['galleys'][$galley['galleyId']]) ? $usage['galleys'][$galley['galleyId']] : array();
			$galley['requests'] = array_sum($byMonth);
		}
		unset($galley);

		$article['desde'] = $this->iso($from);
		$article['hasta'] = $this->iso($to);
		$article['totals'] = IndicadoresStats::totals($usage);
		$article['timeline'] = IndicadoresStats::timeline($usage, $from, $to);
		return $response->withJson($article, 200);
	}

	/**
	 * GET /stats/publications/indicadores/counter/{report:tr|ir}?desde=&hasta=&format=json|tsv
	 */
	public function indicadoresCounter($slimRequest, $response, $args) {
		$request = Application::get()->getRequest();
		$context = $request->getContext();
		IndicadoresSchemaMigration::ensure();

		$period = $this->period($slimRequest);
		if (!$period) return $this->badPeriod($response);
		list($from, $to) = $period;

		$reportId = strtoupper($args['report']);
		$items = IndicadoresArticles::counterItems($context, $reportId, $from, $to, $request);
		$report = IndicadoresCounterReport::build($reportId, IndicadoresArticles::counterHeader($context, $this->plugin), $items, $from, $to);

		if ($slimRequest->getQueryParam('format') === 'tsv') {
			$response->getBody()->write(IndicadoresCounterReport::toTsv($report, $from, $to));
			return $response
				->withHeader('Content-Type', 'text/tab-separated-values; charset=utf-8')
				->withHeader('Content-Disposition', 'attachment; filename="' . $reportId . '_' . $from . '_' . $to . '.tsv"')
				->withStatus(200);
		}
		return $response->withJson($report, 200);
	}

	protected function period($slimRequest) {
		return IndicadoresStats::period($slimRequest->getQueryParam('desde'), $slimRequest->getQueryParam('hasta'));
	}

	protected function badPeriod($response) {
		return IndicadoresApiResponse::validation($response, array('desde' => array(__('plugins.generic.indicadores.period.invalid'))));
	}

	protected function iso($month) {
		return substr($month, 0, 4) . '-' . substr($month, 4, 2);
	}
}
