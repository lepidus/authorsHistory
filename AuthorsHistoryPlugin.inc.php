<?php

/**
 * @file plugins/generic/AuthorsHistory/AuthorsHistoryPlugin.inc.php
 *
 * Copyright (c) 2020-2023 Lepidus Tecnologia
 * Copyright (c) 2020-2023 SciELO
 * Distributed under the GNU GPL v3. For full terms see LICENSE or https://www.gnu.org/licenses/gpl-3.0.txt
 *
 * @class AuthorsHistoryPlugin
 * @ingroup plugins_generic_authorsHistory
 * @brief Plugin class for the Authors History plugin.
 */
import('lib.pkp.classes.plugins.GenericPlugin');
import('plugins.generic.authorsHistory.classes.AuthorsHistoryDAO');
import('plugins.generic.authorsHistory.classes.SubmissionVisibility');


class AuthorsHistoryPlugin extends GenericPlugin
{
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);

        if (!Config::getVar('general', 'installed') || defined('RUNNING_UPGRADE')) {
            return true;
        }

        if ($success && $this->getEnabled($mainContextId)) {
            $authorsHistoryDAO = new AuthorsHistoryDAO();
            DAORegistry::registerDAO('AuthorsHistoryDAO', $authorsHistoryDAO);

            HookRegistry::register('Template::Workflow::Publication', array($this, 'addToWorkflow'));
        }

        return $success;
    }

    private function getAuthorsData($submission, $itemsPerPageLimit, SubmissionVisibility $visibility)
    {
        $listAuthorsData = array();
        $correspondenceContact = $submission->getCurrentPublication()->getData('primaryContactId');
        $contextId = $submission->getData('contextId');

        foreach ($submission->getAuthors() as $author) {
            $authorData = [
                'name' => $author->getFullName(),
                'orcid' => $author->getOrcid(),
                'email' => $author->getEmail(),
                'correspondingAuthor' => ($correspondenceContact == $author->getId()),
            ];

            $givenName = $author->getLocalizedGivenName();
            $authorsHistoryDAO = new AuthorsHistoryDAO();

            $authorSubmissions = $authorsHistoryDAO->getAuthorSubmissions(
                $contextId,
                $authorData['orcid'],
                $authorData['email'],
                $givenName,
                $itemsPerPageLimit,
                $visibility
            );

            $authorData['submissions'] = [];
            foreach ($authorSubmissions as $authorSubmission) {
                $access = $visibility->getAccess($authorSubmission);
                if ($access['workflow'] || $access['published']) {
                    $authorData['submissions'][] = [
                        'submission' => $authorSubmission,
                        'workflow' => $access['workflow'],
                        'published' => $access['published'],
                    ];
                }
            }

            $listAuthorsData[] = $authorData;
        }
        return $listAuthorsData;
    }

    public function addToWorkflow($hookName, $params)
    {
        $smarty = &$params[1];
        $output = &$params[2];
        $submission = $smarty->get_template_vars('submission');
        $request = Application::get()->getRequest();
        $user = $request->getUser();

        if (!$this->userCanViewAuthorsHistory($user, (int) $request->getContext()->getId())) {
            return false;
        }

        $context = $request->getContext();
        $roleIds = $request->getRouter()->getHandler()->getAuthorizedContextObject(ASSOC_TYPE_USER_ROLES);
        $visibility = new SubmissionVisibility($context, $user, (array) $roleIds);
        if (!$visibility->getAccess($submission)['workflow']) {
            return false;
        }

        $itemsPerPage = $context->getData('itemsPerPage');
        $itemsPerPage = (int)$itemsPerPage == 0 ? 10 : $itemsPerPage;

        $smarty->assign([
            'listDataAuthors' => $this->getAuthorsData($submission, $itemsPerPage, $visibility),
            'itemsPerPage' => $itemsPerPage,
            'submissionType' => $this->getSubmissionType()
        ]);

        $output .= sprintf(
            '<tab id="authorsHistory" label="%s">%s</tab>',
            __('plugins.generic.authorsHistory.displayName'),
            $smarty->fetch($this->getTemplateResource('authorsHistory.tpl'))
        );
    }

    /**
     * The authors history lists submissions from other users, so only editorial
     * roles may see it. The Template::Workflow::Publication hook is also called
     * in the author dashboard, where it must not be displayed.
     */
    public function userCanViewAuthorsHistory($user, int $contextId): bool
    {
        if (!$user) {
            return false;
        }

        return $user->hasRole([ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR], $contextId)
            || $user->hasRole([ROLE_ID_SITE_ADMIN], CONTEXT_SITE);
    }

    private function getSubmissionType(): string
    {
        $applicationName = substr(Application::getName(), 0, 3);

        if ($applicationName == 'ops') {
            return 'preprint';
        }

        return 'article';
    }

    public function getDisplayName()
    {
        return __('plugins.generic.authorsHistory.displayName');
    }

    public function getDescription()
    {
        return __('plugins.generic.authorsHistory.description');
    }
}
