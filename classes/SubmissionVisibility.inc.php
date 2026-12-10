<?php

class SubmissionVisibility
{
    /** @var int */
    private $contextId;

    /** @var int */
    private $userId;

    /** @var int[] */
    private $roleIds;

    /** @var bool */
    private $contextPublishes;

    /** @var bool */
    private $canReadArticleReport;

    /** @var array<int, bool> */
    private $workflowAccessBySubmissionId = [];

    /** @var array<int, bool> */
    private $anonymizeAuthorBySubmissionId = [];

    /** @param int[] $roleIds Roles from the core's authorized request context. */
    public function __construct(Context $context, User $user, array $roleIds)
    {
        $this->contextId = (int) $context->getId();
        $this->userId = (int) $user->getId();
        $this->roleIds = $roleIds;
        $this->canReadArticleReport = false;
        if (Application::getName() === 'ojs2' && array_intersect($roleIds, [ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_SITE_ADMIN])) {
            // The reports handler exposes all submissions when the OJS Articles Report is registered.
            PluginRegistry::loadPlugin('reports', 'articles', $this->contextId);
            $this->canReadArticleReport = (bool) PluginRegistry::getPlugin('reports', 'ArticleReportPlugin');
        }
        $this->contextPublishes = $context->getEnabled()
            && $context->getData('publishingMode') != PUBLISHING_MODE_NONE;
    }

    /** @return array{workflow: bool, published: bool} */
    public function getAccess(Submission $submission): array
    {
        if ((int) $submission->getData('contextId') !== $this->contextId) {
            return ['workflow' => false, 'published' => false];
        }

        $submissionId = (int) $submission->getId();
        if (!isset($this->workflowAccessBySubmissionId[$submissionId])) {
            $this->workflowAccessBySubmissionId[$submissionId] = $this->hasEditorialWorkflowAccess($submission);
        }
        $publication = $submission->getCurrentPublication();

        return [
            'workflow' => $this->workflowAccessBySubmissionId[$submissionId] && !$this->isAuthorAnonymized($submission),
            'published' => $this->contextPublishes
                && (int) $submission->getData('status') === STATUS_PUBLISHED
                && $publication
                && (int) $publication->getData('status') === STATUS_PUBLISHED,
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

    public function isAuthorAnonymized(Submission $submission): bool
    {
        $submissionId = (int) $submission->getId();
        if (!isset($this->anonymizeAuthorBySubmissionId[$submissionId])) {
            $reviewAssignment = DAORegistry::getDAO('ReviewAssignmentDAO')
                ->getLastReviewRoundReviewAssignmentByReviewer($submissionId, $this->userId);
            $this->anonymizeAuthorBySubmissionId[$submissionId] = $reviewAssignment
                && $reviewAssignment->getReviewMethod() === SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS;
        }

        return $this->anonymizeAuthorBySubmissionId[$submissionId];
    }

    private function hasEditorialWorkflowAccess(Submission $submission): bool
    {
        $stages = Services::get('user')->getAccessibleWorkflowStages(
            $this->userId,
            $this->contextId,
            $submission,
            $this->roleIds
        );
        $editorialRoles = Application::getWorkflowTypeRoles()[WORKFLOW_TYPE_EDITORIAL];
        foreach ($stages as $roles) {
            if (array_intersect($roles, $editorialRoles)) {
                return true;
            }
        }

        return false;
    }
}
