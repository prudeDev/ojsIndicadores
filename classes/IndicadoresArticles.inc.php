<?php

/**
 * @file plugins/generic/indicadores/classes/IndicadoresArticles.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IndicadoresArticles
 * @ingroup plugins_generic_indicadores
 *
 * @brief What the indicators need of an article: identifiers, issue and
 *        galleys, and its usage turned into COUNTER items.
 */

import('classes.core.Services');
import('plugins.generic.indicadores.classes.IndicadoresStats');

class IndicadoresArticles {

	/**
	 * Published articles of a journal.
	 *
	 * @return array [submissions, total]
	 */
	public static function published($contextId, $count = null, $offset = 0, $searchPhrase = null, $issueId = null) {
		$args = array('contextId' => (int) $contextId, 'status' => STATUS_PUBLISHED, 'orderBy' => 'datePublished', 'orderDirection' => 'DESC');
		if ($searchPhrase) $args['searchPhrase'] = $searchPhrase;
		if ($issueId) $args['issueIds'] = array((int) $issueId);
		$total = Services::get('submission')->getMax($args);
		if ($count) {
			$args['count'] = (int) $count;
			$args['offset'] = (int) $offset;
		}
		$submissions = iterator_to_array(Services::get('submission')->getMany($args), false);
		return array($submissions, $total);
	}

	/**
	 * Identifiers, issue and galleys of an article.
	 */
	public static function describe($submission, $request) {
		$publication = $submission->getCurrentPublication();
		$galleys = array();
		foreach ((array) $publication->getData('galleys') as $galley) {
			$galleys[] = array(
				'galleyId' => (int) $galley->getId(),
				'label' => $galley->getLabel(),
				'remoteUrl' => $galley->getRemoteURL() ?: null,
			);
		}

		$issue = null;
		if ($publication->getData('issueId')) {
			$found = DAORegistry::getDAO('IssueDAO')->getById($publication->getData('issueId'));
			if ($found) {
				$issue = array(
					'issueId' => (int) $found->getId(),
					'identification' => $found->getIssueIdentification(),
				);
			}
		}

		$date = $publication->getData('datePublished');
		return array(
			'submissionId' => (int) $submission->getId(),
			'title' => $publication->getLocalizedFullTitle(),
			'doi' => $publication->getStoredPubId('doi') ?: null,
			'datePublished' => $date ?: null,
			'yop' => $date ? substr($date, 0, 4) : null,
			'url' => $request->getDispatcher()->url($request, ROUTE_PAGE, null, 'article', 'view', $submission->getBestId()),
			'issue' => $issue,
			'galleys' => $galleys,
		);
	}

	/**
	 * The journal as a COUNTER item (TR title, IR parent).
	 */
	public static function journalItem($context, $request) {
		return array(
			'title' => $context->getLocalizedName(),
			'issnPrint' => $context->getData('printIssn') ?: null,
			'issnOnline' => $context->getData('onlineIssn') ?: null,
			'proprietaryId' => $context->getPath(),
			'uri' => $request->getDispatcher()->url($request, ROUTE_PAGE, $context->getPath()),
		);
	}

	/**
	 * COUNTER items: TR has the journal once per year of publication of
	 * its articles; IR has every article, with the journal as parent.
	 */
	public static function counterItems($context, $reportId, $from, $to, $request) {
		list($submissions) = self::published($context->getId());
		$ids = array();
		foreach ($submissions as $submission) $ids[] = (int) $submission->getId();
		$usage = $ids ? IndicadoresStats::usage($context->getId(), $from, $to, $ids) : array();
		$journal = self::journalItem($context, $request);

		$items = array();
		$byYop = array();
		foreach ($submissions as $submission) {
			$id = (int) $submission->getId();
			if (!isset($usage[$id])) continue;
			$u = $usage[$id];
			$requests = self::sum($u['downloads'], $u['clicks']);
			$investigations = self::sum($u['views'], $requests);
			$date = $submission->getCurrentPublication()->getData('datePublished');
			$yop = $date ? substr($date, 0, 4) : null;

			if ($reportId === 'TR') {
				$key = (string) $yop;
				if (!isset($byYop[$key])) {
					$byYop[$key] = array_merge($journal, array('yop' => $yop, 'investigations' => array(), 'requests' => array()));
				}
				$byYop[$key]['investigations'] = self::sum($byYop[$key]['investigations'], $investigations);
				$byYop[$key]['requests'] = self::sum($byYop[$key]['requests'], $requests);
				continue;
			}

			$article = self::describe($submission, $request);
			$items[] = array(
				'title' => $article['title'],
				'doi' => $article['doi'],
				'proprietaryId' => $context->getPath() . ':' . $id,
				'uri' => $article['url'],
				'yop' => $yop,
				'investigations' => $investigations,
				'requests' => $requests,
				'parent' => $journal,
			);
		}
		if ($reportId === 'TR') {
			ksort($byYop);
			$items = array_values($byYop);
		}
		return $items;
	}

	/**
	 * Header data of the COUNTER reports of a journal.
	 */
	public static function counterHeader($context, $plugin) {
		return array(
			'institutionName' => $context->getLocalizedName(),
			'institutionId' => $context->getPath(),
			'platform' => $context->getLocalizedName(),
			'publisher' => $context->getData('publisherInstitution') ?: $context->getLocalizedName(),
			'createdBy' => $context->getLocalizedName(),
			'registryRecord' => $plugin->getSetting($context->getId(), 'registryRecord') ?: null,
		);
	}

	public static function sum($a, $b) {
		foreach ($b as $month => $n) {
			$a[$month] = (isset($a[$month]) ? $a[$month] : 0) + $n;
		}
		return $a;
	}
}
