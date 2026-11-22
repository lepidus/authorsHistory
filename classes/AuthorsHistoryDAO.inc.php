<?php

/**
 * @file plugins/generic/authorsHistory/classes/AuthorsHistoryDAO.inc.php
 *
 * Copyright (c) 2020-2023 Lepidus Tecnologia
 * Copyright (c) 2020-2023 SciELO
 * Distributed under the GNU GPL v3. For full terms see LICENSE or https://www.gnu.org/licenses/gpl-3.0.txt
 *
 * @class AuthorsHistoryDAO
 * @ingroup plugins_generic_authorsHistory
 * @brief Operations for retrieving authors data
 */

import('lib.pkp.classes.db.DAO');

class AuthorsHistoryDAO extends DAO
{
    public function getAuthorsByORCID($orcid)
    {
        $authorsResult = $this->retrieve(
            "SELECT author_id FROM author_settings WHERE setting_name = 'orcid' AND setting_value = ?",
            [$orcid]
        );
        $authors = (new DAOResultFactory($authorsResult, $this, '_authorFromRow'))->toArray();

        return $authors;
    }

    public function getAuthorsByEmail($email)
    {
        $authorsResult = $this->retrieve(
            "SELECT author_id FROM authors WHERE email = ?",
            [$email]
        );
        $authors = (new DAOResultFactory($authorsResult, $this, '_authorFromRow'))->toArray();

        return $authors;
    }


    public function getAuthorIdByGivenNameAndEmail($givenName, $email)
    {
        $authorsResult = $this->retrieve(
            "SELECT authors.author_id FROM authors
            INNER JOIN author_settings
            ON authors.author_id = author_settings.author_id
            AND author_settings.setting_name = 'givenName' AND author_settings.setting_value = ?
            WHERE authors.email = ?",
            [$givenName, $email]
        );
        $authors = (new DAOResultFactory($authorsResult, $this, '_authorFromRow'))->toArray();

        return $authors;
    }

    public function getSimilarAuthors(
        $email,
        $orcid,
        $givenName,
        $itemsPerPageLimit,
        ?SubmissionVisibility $visibility = null,
        ?int $contextId = null
    ) {
        $authors = [];

        if (!empty($email)) {
            $authorsByEmail = $this->getAuthorsByEmail($email);
            $emailMatchCount = count($authorsByEmail);
            if ($visibility && $emailMatchCount > $itemsPerPageLimit) {
                $emailMatchCount = 0;
                foreach ($authorsByEmail as $authorId) {
                    $submission = $this->getSubmittedAuthorSubmission($authorId, $contextId, $visibility);
                    if ($submission && ++$emailMatchCount > $itemsPerPageLimit) {
                        break;
                    }
                }
            }
            $authors = $emailMatchCount > $itemsPerPageLimit
                ? $this->getAuthorIdByGivenNameAndEmail($givenName, $email)
                : $authorsByEmail;
        }

        if (!empty($orcid)) {
            $authorsFromOrcid = $this->getAuthorsByORCID($orcid);
            $authors = array_unique(array_merge($authors, $authorsFromOrcid));
        }

        return $authors;
    }

    public function getAuthorSubmissions(
        $contextId,
        $orcid,
        $email,
        $givenName,
        $itemsPerPageLimit,
        ?SubmissionVisibility $visibility = null
    ) {
        $authors = $this->getSimilarAuthors($email, $orcid, $givenName, $itemsPerPageLimit, $visibility, $contextId);
        $submissions = [];
        foreach ($authors as $authorId) {
            $submission = $this->getSubmittedAuthorSubmission($authorId, $contextId, $visibility);
            if ($submission && !isset($submissions[$submission->getId()])) {
                $submissions[$submission->getId()] = $submission;
            }
        }

        return array_values($submissions);
    }

    private function getSubmittedAuthorSubmission(
        $authorId,
        ?int $contextId,
        ?SubmissionVisibility $visibility
    ): ?Submission {
        $author = DAORegistry::getDAO('AuthorDAO')->getById($authorId);
        if (!$author) {
            return null;
        }

        $publication = DAORegistry::getDAO('PublicationDAO')->getById($author->getData('publicationId'));
        if (!$publication) {
            return null;
        }

        $submission = DAORegistry::getDAO('SubmissionDAO')->getById($publication->getData('submissionId'));
        if (!$submission || (int) $submission->getData('contextId') !== $contextId || !$submission->getData('dateSubmitted')) {
            return null;
        }

        if ($visibility && !$visibility->canViewAuthorship(
            $submission,
            (int) $publication->getId(),
            (int) $publication->getData('status') === STATUS_PUBLISHED
        )) {
            return null;
        }

        return $submission;
    }

    public function _authorFromRow($row)
    {
        return $row['author_id'];
    }
}
