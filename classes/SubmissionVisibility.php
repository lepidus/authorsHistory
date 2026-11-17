<?php

namespace APP\plugins\generic\authorsHistory\classes;

use APP\core\Application;
use APP\facades\Repo;
use APP\journal\Journal;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\db\DAORegistry;
use PKP\submission\PKPSubmission;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\user\User;

class SubmissionVisibility
{
    private int $contextId;
    private int $userId;
    /** @var int[] */
    private array $roleIds;
    private bool $contextPublishes;

    /** @var array<int, bool> */
    private array $workflowAccessBySubmissionId = [];

    /** @var array<int, bool> */
    private array $anonymizeAuthorBySubmissionId = [];

    /** @param int[] $roleIds Roles from the core's authorized request context. */
    public function __construct(Context $context, User $user, array $roleIds)
    {
        $this->contextId = (int) $context->getId();
        $this->userId = (int) $user->getId();
        $this->roleIds = $roleIds;
        $this->contextPublishes = $context->getEnabled()
            && (!($context instanceof Journal) || $context->getData('publishingMode') != Journal::PUBLISHING_MODE_NONE);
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

    public function canViewAuthorship(Submission $submission, bool $authorPublicationIsPublished): bool
    {
        $access = $this->getAccess($submission);
        return $access['workflow'] || ($access['published'] && $authorPublicationIsPublished);
    }

    public function isAuthorAnonymized(Submission $submission): bool
    {
        $submissionId = (int) $submission->getId();
        if (!isset($this->anonymizeAuthorBySubmissionId[$submissionId])) {
            $reviewAssignment = DAORegistry::getDAO('ReviewAssignmentDAO')
                ->getLastReviewRoundReviewAssignmentByReviewer($submissionId, $this->userId);
            $this->anonymizeAuthorBySubmissionId[$submissionId] = $reviewAssignment
                && $reviewAssignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS;
        }

        return $this->anonymizeAuthorBySubmissionId[$submissionId];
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
