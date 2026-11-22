<?php

namespace APP\plugins\generic\authorsHistory\classes;

use APP\core\Application;
use APP\facades\Repo;
use APP\submission\Submission;
use PKP\API\v1\submissions\AnonymizeData;
use PKP\context\Context;
use PKP\plugins\PluginRegistry;
use PKP\security\Role;
use PKP\core\PKPRequest;
use PKP\submission\PKPSubmission;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\user\User;

class SubmissionVisibility
{
    private PKPRequest $request;
    private int $contextId;
    private int $userId;
    /** @var int[] */
    private array $roleIds;
    private bool $contextPublishes;
    private bool $canReadArticleReport;

    /** @var array<int, bool> */
    private array $workflowAccessBySubmissionId = [];

    /** @var array<int, bool> */
    private array $anonymizeAuthorBySubmissionId = [];

    /** @param int[] $roleIds Roles from the core's authorized request context. */
    public function __construct(Context $context, User $user, array $roleIds, PKPRequest $request)
    {
        $this->contextId = (int) $context->getId();
        $this->userId = (int) $user->getId();
        $this->roleIds = $roleIds;
        $this->request = $request;
        $this->canReadArticleReport = false;
        if (Application::getName() === 'ojs2' && array_intersect($roleIds, [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_SITE_ADMIN])) {
            // The reports handler exposes all submissions when the OJS Articles Report is registered.
            PluginRegistry::loadPlugin('reports', 'articles', $this->contextId);
            $this->canReadArticleReport = (bool) PluginRegistry::getPlugin('reports', 'ArticleReportPlugin');
        }
        $this->contextPublishes = $context->getEnabled()
            && $context->getData('publishingMode') != $context::PUBLISHING_MODE_NONE;
    }

    /** @return array{workflow: bool, published: bool} */
    public function getAccess(Submission $submission): array
    {
        if ((int) $submission->getData('contextId') !== $this->contextId) {
            return ['workflow' => false, 'published' => false];
        }

        $submissionId = (int) $submission->getId();
        $this->workflowAccessBySubmissionId[$submissionId] ??= $this->hasEditorialWorkflowAccess($submission);
        $publication = $submission->getCurrentPublication();

        return [
            'workflow' => $this->workflowAccessBySubmissionId[$submissionId] && !$this->isAuthorAnonymized($submission),
            'published' => $this->contextPublishes
                && (int) $submission->getData('status') === PKPSubmission::STATUS_PUBLISHED
                && $publication
                && (int) $publication->getData('status') === PKPSubmission::STATUS_PUBLISHED,
        ];
    }

    public function canViewAuthorship(Submission $submission, int $authorPublicationId, bool $authorPublicationIsPublished): bool
    {
        $access = $this->getAccess($submission);
        if ($access['workflow'] || ($access['published'] && $authorPublicationIsPublished)) {
            return true;
        }

        return $this->canReadArticleReport
            && (int) $submission->getData('contextId') === $this->contextId
            && $authorPublicationId === (int) $submission->getData('currentPublicationId');
    }

    private function isAuthorAnonymized(Submission $submission): bool
    {
        $submissionId = (int) $submission->getId();
        return $this->anonymizeAuthorBySubmissionId[$submissionId] ??= $this->shouldAnonymizeAuthor($submission);
    }

    private function shouldAnonymizeAuthor(Submission $submission): bool
    {
        if (method_exists(AnonymizeData::class, 'submissionsToAnonymizeByAuthor')) {
            $anonymizer = new class ($this->request) {
                use AnonymizeData;

                public function __construct(private PKPRequest $request)
                {
                }

                public function getRequest(): PKPRequest
                {
                    return $this->request;
                }
            };
            return $anonymizer->submissionsToAnonymizeByAuthor($submission) !== [];
        }

        $reviewAssignment = Repo::reviewAssignment()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByReviewerIds([$this->userId], true)
            ->getMany()
            ->first();
        return $reviewAssignment
            && $reviewAssignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS;
    }

    private function hasEditorialWorkflowAccess(Submission $submission): bool
    {
        $stages = Repo::user()->getAccessibleWorkflowStages(
            $this->userId,
            $this->contextId,
            $submission,
            $this->roleIds
        );
        $editorialRoles = Application::getWorkflowTypeRoles()[Application::WORKFLOW_TYPE_EDITORIAL];
        foreach ($stages as $roles) {
            if (array_intersect($roles, $editorialRoles)) {
                return true;
            }
        }

        return false;
    }
}
