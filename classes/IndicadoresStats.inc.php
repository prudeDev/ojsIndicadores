<?php

/**
 * @file plugins/generic/indicadores/classes/IndicadoresStats.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IndicadoresStats
 * @ingroup plugins_generic_indicadores
 *
 * @brief Usage of the articles of a journal, by month:
 *          views      visits to the article page (metrics, assoc submission)
 *          downloads  downloads of the files of its galleys (metrics,
 *                     assoc submission file), also split by galley
 *          clicks     valid clicks to remote PDFs (indicadores_clics)
 *
 *        OJS's usageStats plugin already leaves robots and double clicks
 *        out of `metrics`; IndicadoresClicDAO does the same for the clicks.
 */

import('plugins.generic.indicadores.classes.IndicadoresClicDAO');

use Illuminate\Database\Capsule\Manager as Capsule;

class IndicadoresStats {

	/**
	 * Period from "YYYY-MM" values. Default: the last 12 full months.
	 *
	 * @return array|null [from YYYYMM, to YYYYMM], null when not valid
	 */
	public static function period($desde, $hasta, $now = null) {
		$now = $now ?: time();
		if (!$desde && !$hasta) {
			$to = date('Ym', strtotime(date('Y-m-01', $now) . ' -1 month'));
			$from = date('Ym', strtotime(date('Y-m-01', $now) . ' -12 months'));
			return array($from, $to);
		}
		$from = self::month($desde ?: $hasta);
		$to = self::month($hasta ?: date('Y-m', $now));
		if (!$from || !$to || $from > $to) {
			return null;
		}
		return array($from, $to);
	}

	/**
	 * "2026-03" → "202603"
	 */
	public static function month($value) {
		if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', (string) $value, $m)) {
			return null;
		}
		return $m[1] . $m[2];
	}

	/**
	 * Every month of the period, as YYYYMM.
	 */
	public static function months($from, $to) {
		$months = array();
		$t = mktime(0, 0, 0, (int) substr($from, 4, 2), 1, (int) substr($from, 0, 4));
		while (($m = date('Ym', $t)) <= $to) {
			$months[] = $m;
			$t = strtotime('+1 month', $t);
		}
		return $months;
	}

	/**
	 * Usage by article.
	 *
	 * @param int $contextId
	 * @param string $from YYYYMM
	 * @param string $to YYYYMM
	 * @param array|null $submissionIds null for every article
	 * @return array [submissionId => {views, downloads, clicks, galleys}]
	 *   each value a [YYYYMM => count] map (galleys: [id => map])
	 */
	public static function usage($contextId, $from, $to, $submissionIds = null) {
		$articles = array();
		$touch = function ($id) use (&$articles) {
			if (!isset($articles[$id])) {
				$articles[$id] = array('views' => array(), 'downloads' => array(), 'clicks' => array(), 'galleys' => array());
			}
		};

		$base = function () use ($contextId, $from, $to, $submissionIds) {
			$query = Capsule::table('metrics')
				->where('metric_type', METRIC_TYPE_COUNTER)
				->where('context_id', (int) $contextId)
				->whereBetween('month', array($from, $to));
			if ($submissionIds !== null) {
				$query->whereIn('submission_id', array_map('intval', $submissionIds));
			}
			return $query;
		};

		$views = $base()
			->where('assoc_type', ASSOC_TYPE_SUBMISSION)
			->select('submission_id', 'month', Capsule::raw('SUM(metric) as total'))
			->groupBy('submission_id', 'month')
			->get();
		foreach ($views as $row) {
			$id = (int) $row->submission_id;
			$touch($id);
			$articles[$id]['views'][$row->month] = (int) $row->total;
		}

		$downloads = $base()
			->where('assoc_type', ASSOC_TYPE_SUBMISSION_FILE)
			->select('submission_id', 'representation_id', 'month', Capsule::raw('SUM(metric) as total'))
			->groupBy('submission_id', 'representation_id', 'month')
			->get();

		foreach ($downloads as $row) {
			$id = (int) $row->submission_id;
			$touch($id);
			$total = (int) $row->total;
			self::add($articles[$id]['downloads'], $row->month, $total);
			if ($row->representation_id) {
				$galleyId = (int) $row->representation_id;
				if (!isset($articles[$id]['galleys'][$galleyId])) $articles[$id]['galleys'][$galleyId] = array();
				self::add($articles[$id]['galleys'][$galleyId], $row->month, $total);
			}
		}

		foreach (IndicadoresClicDAO::counts($contextId, $from, $to, $submissionIds) as $id => $byMonth) {
			$touch($id);
			$articles[$id]['clicks'] = $byMonth;
		}
		foreach (IndicadoresClicDAO::countsByGalley($contextId, $from, $to, $submissionIds) as $id => $galleys) {
			foreach ($galleys as $galleyId => $byMonth) {
				if (!isset($articles[$id]['galleys'][$galleyId])) $articles[$id]['galleys'][$galleyId] = array();
				foreach ($byMonth as $month => $n) self::add($articles[$id]['galleys'][$galleyId], $month, $n);
			}
		}

		return $articles;
	}

	/**
	 * Totals of one article's usage.
	 */
	public static function totals($usage) {
		$views = array_sum($usage['views']);
		$downloads = array_sum($usage['downloads']);
		$clicks = array_sum($usage['clicks']);
		return array('views' => $views, 'downloads' => $downloads, 'remoteClicks' => $clicks, 'requests' => $downloads + $clicks);
	}

	/**
	 * Month by month, with every month of the period present.
	 */
	public static function timeline($usage, $from, $to) {
		$rows = array();
		foreach (self::months($from, $to) as $m) {
			$downloads = isset($usage['downloads'][$m]) ? $usage['downloads'][$m] : 0;
			$clicks = isset($usage['clicks'][$m]) ? $usage['clicks'][$m] : 0;
			$rows[] = array(
				'month' => substr($m, 0, 4) . '-' . substr($m, 4, 2),
				'views' => isset($usage['views'][$m]) ? $usage['views'][$m] : 0,
				'downloads' => $downloads,
				'remoteClicks' => $clicks,
				'requests' => $downloads + $clicks,
			);
		}
		return $rows;
	}

	public static function emptyUsage() {
		return array('views' => array(), 'downloads' => array(), 'clicks' => array(), 'galleys' => array());
	}

	protected static function add(&$map, $month, $n) {
		$map[$month] = (isset($map[$month]) ? $map[$month] : 0) + $n;
	}
}
