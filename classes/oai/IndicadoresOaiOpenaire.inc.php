<?php

/**
 * @file plugins/generic/indicadores/classes/oai/IndicadoresOaiOpenaire.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class IndicadoresOaiOpenaire
 * @ingroup plugins_generic_indicadores
 *
 * @brief OAI-PMH metadata format `oai_openaire`: OpenAIRE Guidelines for
 *        Literature Repositories v4. One record per article, as OJS's own
 *        OAI does.
 *
 *        toXml() reads OJS objects; build() is pure and gets an array, so it
 *        can be tested without OJS.
 */

import('lib.pkp.classes.oai.OAIStruct');
import('classes.core.Services');

class IndicadoresOaiOpenaire extends OAIMetadataFormat {

	const PREFIX = 'oai_openaire';
	const SCHEMA = 'https://www.openaire.eu/schema/repo-lit/4.0/openaire.xsd';
	const NS = 'http://namespace.openaire.eu/schema/oaire/';
	const NS_DATACITE = 'http://datacite.org/schema/kernel-4';
	const NS_DC = 'http://purl.org/dc/elements/1.1/';

	/** ISO 639-1 → ISO 639-3, for dc:language. */
	const LANGUAGES = array(
		'es' => 'spa', 'en' => 'eng', 'pt' => 'por', 'fr' => 'fra', 'de' => 'deu', 'it' => 'ita',
		'ca' => 'cat', 'eu' => 'eus', 'gl' => 'glg', 'ru' => 'rus', 'zh' => 'zho', 'ja' => 'jpn', 'ar' => 'ara',
	);

	/** COAR resource types. */
	const TYPES = array(
		'journal article' => 'http://purl.org/coar/resource_type/c_6501',
		'review' => 'http://purl.org/coar/resource_type/c_efa0',
		'editorial' => 'http://purl.org/coar/resource_type/c_b239',
	);

	/**
	 * @copydoc OAIMetadataFormat::toXml()
	 */
	public function toXml($record, $format = null) {
		return self::build(self::collect(
			$record->getData('article'),
			$record->getData('journal'),
			$record->getData('issue'),
			(array) $record->getData('galleys')
		));
	}

	/**
	 * The record data of an article.
	 */
	public static function collect($submission, $journal, $issue, $galleys) {
		$publication = $submission->getCurrentPublication();
		$locale = $submission->getData('locale') ?: $journal->getPrimaryLocale();
		$request = Application::get()->getRequest();
		$url = $request->getDispatcher()->url($request, ROUTE_PAGE, $journal->getPath(), 'article', 'view', $submission->getBestId());

		$creators = array();
		foreach ((array) $publication->getData('authors') as $author) {
			$creators[] = array(
				'given' => $author->getLocalizedGivenName(),
				'family' => $author->getLocalizedFamilyName(),
				'orcid' => $author->getData('orcid'),
				'affiliation' => $author->getLocalizedAffiliation(),
				'ror' => $author->getData('rorId'),
			);
		}

		$subjects = array();
		foreach (array('keywords', 'subjects', 'disciplines') as $vocab) {
			$values = $publication->getData($vocab, $locale);
			foreach ((array) $values as $value) $subjects[] = $value;
		}

		$fileUrl = null;
		$format = null;
		foreach ($galleys as $galley) {
			$remote = $galley->getRemoteURL();
			$isPdf = $galley->getFileType() === 'application/pdf' || ($remote && preg_match('#\.pdf($|\?)#i', $remote));
			if (!$isPdf && !$remote) continue;
			$fileUrl = $remote ?: $request->getDispatcher()->url($request, ROUTE_PAGE, $journal->getPath(), 'article', 'download', array($submission->getBestId(), $galley->getBestGalleyId()));
			$format = 'application/pdf';
			break;
		}

		$pages = preg_match('/^\s*(\w+)\s*(?:[-–—]\s*(\w+))?\s*$/u', (string) $publication->getData('pages'), $m) ? $m : array();
		$issns = array();
		if ($journal->getData('onlineIssn')) $issns[] = $journal->getData('onlineIssn');
		if ($journal->getData('printIssn')) $issns[] = $journal->getData('printIssn');

		return array(
			'title' => $publication->getLocalizedTitle($locale),
			'subtitle' => $publication->getLocalizedData('subtitle', $locale),
			'creators' => $creators,
			'contributors' => array(),
			'funders' => (array) $publication->getData('funders'),
			'issns' => $issns,
			'language' => $locale,
			'publisher' => $journal->getData('publisherInstitution') ?: $journal->getLocalizedName(),
			'date' => $publication->getData('datePublished'),
			'type' => 'journal article',
			'abstract' => trim(strip_tags((string) $publication->getLocalizedData('abstract', $locale))),
			'format' => $format,
			'doi' => $publication->getStoredPubId('doi'),
			'url' => $url,
			'subjects' => array_values(array_unique(array_filter(array_map('trim', $subjects)))),
			'license' => $publication->getData('licenseUrl') ?: $journal->getData('licenseUrl'),
			'fileUrl' => $fileUrl,
			'citation' => array(
				'title' => $journal->getLocalizedName(),
				'volume' => $issue && $issue->getVolume() ? (string) $issue->getVolume() : null,
				'issue' => $issue && $issue->getNumber() ? (string) $issue->getNumber() : null,
				'startPage' => isset($m[1]) ? $m[1] : null,
				'endPage' => isset($m[2]) ? $m[2] : null,
			),
		);
	}

	/**
	 * <resource> element of a record.
	 */
	public static function build($data) {
		$doc = new DOMDocument('1.0', 'UTF-8');
		$root = $doc->createElementNS(self::NS, 'oaire:resource');
		$doc->appendChild($root);
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:datacite', self::NS_DATACITE);
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dc', self::NS_DC);
		$root->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:schemaLocation', self::NS . ' ' . self::SCHEMA);

		$el = function ($parent, $ns, $name, $text = null, $attrs = array()) use ($doc) {
			$node = $doc->createElementNS($ns, $name);
			if ($text !== null) $node->appendChild($doc->createTextNode((string) $text));
			foreach ($attrs as $k => $v) $node->setAttribute($k, $v);
			$parent->appendChild($node);
			return $node;
		};

		// Titles
		$titles = $el($root, self::NS_DATACITE, 'datacite:titles');
		$el($titles, self::NS_DATACITE, 'datacite:title', $data['title']);
		if (!empty($data['subtitle'])) {
			$el($titles, self::NS_DATACITE, 'datacite:title', $data['subtitle'], array('titleType' => 'Subtitle'));
		}

		// Creators
		$creators = $el($root, self::NS_DATACITE, 'datacite:creators');
		foreach ($data['creators'] as $person) {
			$creator = $el($creators, self::NS_DATACITE, 'datacite:creator');
			self::person($el, $creator, $person, 'creator');
		}

		// Contributors (volume editors)
		if (!empty($data['contributors'])) {
			$contributors = $el($root, self::NS_DATACITE, 'datacite:contributors');
			foreach ($data['contributors'] as $person) {
				$contributor = $el($contributors, self::NS_DATACITE, 'datacite:contributor', null, array('contributorType' => 'Editor'));
				self::person($el, $contributor, $person, 'contributor');
			}
		}

		// Funding
		if (!empty($data['funders'])) {
			$refs = $el($root, self::NS, 'oaire:fundingReferences');
			foreach ($data['funders'] as $funder) {
				$awards = !empty($funder['awards']) ? $funder['awards'] : array(null);
				foreach ($awards as $award) {
					$ref = $el($refs, self::NS, 'oaire:fundingReference');
					$el($ref, self::NS, 'oaire:funderName', $funder['name']);
					if (!empty($funder['funderId'])) {
						$el($ref, self::NS, 'oaire:funderIdentifier', 'https://doi.org/' . $funder['funderId'], array('funderIdentifierType' => 'Crossref Funder ID'));
					}
					if ($award) $el($ref, self::NS, 'oaire:awardNumber', $award);
				}
			}
		}

		// Other identifier: the article page, when the DOI is the main one
		if (!empty($data['doi'])) {
			$alt = $el($root, self::NS_DATACITE, 'datacite:alternateIdentifiers');
			$el($alt, self::NS_DATACITE, 'datacite:alternateIdentifier', $data['url'], array('alternateIdentifierType' => 'URL'));
		}

		// The journal the article is part of
		if (!empty($data['issns'])) {
			$related = $el($root, self::NS_DATACITE, 'datacite:relatedIdentifiers');
			foreach ($data['issns'] as $issn) {
				$el($related, self::NS_DATACITE, 'datacite:relatedIdentifier', $issn, array('relatedIdentifierType' => 'ISSN', 'relationType' => 'IsPartOf'));
			}
		}

		// Language, publisher, date
		$lang = strtolower(substr((string) $data['language'], 0, 2));
		if (isset(self::LANGUAGES[$lang])) $el($root, self::NS_DC, 'dc:language', self::LANGUAGES[$lang]);
		if (!empty($data['publisher'])) $el($root, self::NS_DC, 'dc:publisher', $data['publisher']);
		if (!empty($data['date'])) {
			$dates = $el($root, self::NS_DATACITE, 'datacite:dates');
			$el($dates, self::NS_DATACITE, 'datacite:date', substr($data['date'], 0, 10), array('dateType' => 'Issued'));
		}

		// Resource type
		$type = isset(self::TYPES[$data['type']]) ? $data['type'] : 'journal article';
		$el($root, self::NS, 'oaire:resourceType', $type, array('resourceTypeGeneral' => 'literature', 'uri' => self::TYPES[$type]));

		if (!empty($data['abstract'])) $el($root, self::NS_DC, 'dc:description', $data['abstract']);
		if (!empty($data['format'])) $el($root, self::NS_DC, 'dc:format', $data['format']);

		// Identifier: the DOI, or the article page
		if (!empty($data['doi'])) {
			$el($root, self::NS_DATACITE, 'datacite:identifier', $data['doi'], array('identifierType' => 'DOI'));
		} else {
			$el($root, self::NS_DATACITE, 'datacite:identifier', $data['url'], array('identifierType' => 'URL'));
		}

		// Access rights: the journal publishes in open access
		$el($root, self::NS_DATACITE, 'datacite:rights', 'open access', array('rightsURI' => 'http://purl.org/coar/access_right/c_abf2'));

		if (!empty($data['subjects'])) {
			$subjects = $el($root, self::NS_DATACITE, 'datacite:subjects');
			foreach ($data['subjects'] as $subject) $el($subjects, self::NS_DATACITE, 'datacite:subject', $subject);
		}

		if (!empty($data['license'])) {
			$attrs = array('uri' => $data['license']);
			if (!empty($data['date'])) $attrs['startDate'] = substr($data['date'], 0, 10);
			$el($root, self::NS, 'oaire:licenseCondition', self::licenseName($data['license']), $attrs);
		}

		// Version of record
		$el($root, self::NS, 'oaire:version', 'VoR', array('uri' => 'http://purl.org/coar/version/c_970fb48d4fbd8a85'));

		if (!empty($data['fileUrl'])) {
			$el($root, self::NS, 'oaire:file', $data['fileUrl'], array(
				'accessRightsURI' => 'http://purl.org/coar/access_right/c_abf2',
				'mimeType' => 'application/pdf',
				'objectType' => 'fulltext',
			));
		}

		// Bibliographic citation
		$citation = isset($data['citation']) ? $data['citation'] : array();
		foreach (array('title' => 'citationTitle', 'volume' => 'citationVolume', 'issue' => 'citationIssue', 'startPage' => 'citationStartPage', 'endPage' => 'citationEndPage') as $key => $name) {
			if (isset($citation[$key]) && (string) $citation[$key] !== '') $el($root, self::NS, 'oaire:' . $name, $citation[$key]);
		}

		return $doc->saveXML($root);
	}

	protected static function person($el, $parent, $person, $kind) {
		$ns = self::NS_DATACITE;
		$name = trim($person['family'] . ', ' . $person['given'], ', ');
		$el($parent, $ns, 'datacite:' . $kind . 'Name', $name, array('nameType' => 'Personal'));
		if (!empty($person['given'])) $el($parent, $ns, 'datacite:givenName', $person['given']);
		if (!empty($person['family'])) $el($parent, $ns, 'datacite:familyName', $person['family']);
		if (!empty($person['orcid'])) {
			$id = preg_replace('#^https?://(sandbox\.)?orcid\.org/#i', '', $person['orcid']);
			$el($parent, $ns, 'datacite:nameIdentifier', $id, array('nameIdentifierScheme' => 'ORCID', 'schemeURI' => 'https://orcid.org'));
		}
		if (!empty($person['affiliation'])) {
			$attrs = array();
			if (!empty($person['ror'])) {
				$attrs = array('affiliationIdentifier' => $person['ror'], 'affiliationIdentifierScheme' => 'ROR', 'schemeURI' => 'https://ror.org');
			}
			$el($parent, $ns, 'datacite:affiliation', $person['affiliation'], $attrs);
		}
	}

	protected static function licenseName($url) {
		if (preg_match('#creativecommons\.org/licenses/([a-z\-]+)/([\d.]+)#i', $url, $m)) {
			return 'Creative Commons ' . strtoupper($m[1]) . ' ' . $m[2];
		}
		return $url;
	}
}
