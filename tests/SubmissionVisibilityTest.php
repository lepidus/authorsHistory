<?php

use APP\core\Application;
use APP\plugins\generic\authorsHistory\classes\AuthorsHistoryDAO;
use APP\plugins\generic\authorsHistory\classes\SubmissionVisibility;
use Illuminate\Support\Facades\DB;
use PKP\security\Role;
use PKP\submission\PKPSubmission;
use PKP\tests\PKPTestCase;
use PKP\user\User;

class SubmissionVisibilityTest extends PKPTestCase
{
    public function testHistoryUsesTheMatchingVersionAndTheApplicationsReportScope(): void
    {
        DB::connection()->beginTransaction();
        try {
            $context = Application::getContextDAO()->getById(1);
            $context->setData('enabled', true);
            $context->setData('publishingMode', $context::PUBLISHING_MODE_OPEN);
            $contextId = (int) $context->getId();
            $user = new User();
            $user->setId(DB::table('users')->insertGetId([
                'username' => 'history-scope-fixture',
                'password' => '',
                'email' => 'history-scope-fixture@example.test',
                'date_registered' => '2026-01-01 00:00:00',
            ], 'user_id'));
            $group = DB::table('user_groups')->where('context_id', $contextId)
                ->where('role_id', Role::ROLE_ID_SUB_EDITOR)->value('user_group_id');
            $this->assertNotNull($group);
            DB::table('user_user_groups')->insert(['user_id' => $user->getId(), 'user_group_id' => $group]);
            $request = $this->createMock(\APP\core\Request::class);
            $request->method('getUser')->willReturn($user);
            $visibility = new SubmissionVisibility($context, $user, [Role::ROLE_ID_SUB_EDITOR], $request);
            $authorGroup = (int) DB::table('user_groups')->where('context_id', $contextId)
                ->where('role_id', Role::ROLE_ID_AUTHOR)->value('user_group_id');

            $currentId = $this->createMatch($contextId, $authorGroup, PKPSubmission::STATUS_QUEUED, true, false);
            $this->createMatch($contextId, $authorGroup, PKPSubmission::STATUS_PUBLISHED, false, false);
            $oldPublicId = $this->createMatch($contextId, $authorGroup, PKPSubmission::STATUS_PUBLISHED, false, true);

            $expectedIds = Application::getName() === 'ojs2' ? [$currentId, $oldPublicId] : [$oldPublicId];
            $dao = new AuthorsHistoryDAO();
            $history = $dao->getAuthorSubmissions($contextId, '', 'history-match@example.test', '', 25, $visibility);
            $ids = array_values(array_map(static function ($submission) {
                return (int) $submission->getId();
            }, $history));
            sort($ids);
            $this->assertSame($expectedIds, $ids);
            foreach ($history as $submission) {
                $this->assertFalse($visibility->getAccess($submission)['workflow']);
            }

            $context->setData('publishingMode', $context::PUBLISHING_MODE_NONE);
            $visibility = new SubmissionVisibility($context, $user, [Role::ROLE_ID_SUB_EDITOR], $request);
            $rows = $dao->getAuthorSubmissions($contextId, '', 'history-match@example.test', '', 25, $visibility);
            $this->assertCount(Application::getName() === 'ojs2' ? 1 : 0, $rows);
        } finally {
            DB::connection()->rollBack();
        }
    }

    private function createMatch(int $contextId, int $authorGroup, int $status, bool $current, bool $previousPublished): int
    {
        $submissionId = (int) DB::table('submissions')->insertGetId([
            'context_id' => $contextId,
            'date_submitted' => '2026-01-01 00:00:00',
            'submission_progress' => '',
            'status' => $status,
        ], 'submission_id');
        $currentId = (int) DB::table('publications')->insertGetId([
            'submission_id' => $submissionId,
            'status' => $status,
        ], 'publication_id');
        DB::table('submissions')->where('submission_id', $submissionId)->update(['current_publication_id' => $currentId]);
        DB::table('publication_settings')->insert([
            'publication_id' => $currentId,
            'locale' => 'en',
            'setting_name' => 'title',
            'setting_value' => 'History scope fixture',
        ]);
        $matchingId = $current ? $currentId : DB::table('publications')->insertGetId([
            'submission_id' => $submissionId,
            'status' => $previousPublished ? PKPSubmission::STATUS_PUBLISHED : PKPSubmission::STATUS_QUEUED,
            'version' => 2,
        ], 'publication_id');
        DB::table('authors')->insert([
            'publication_id' => $matchingId,
            'user_group_id' => $authorGroup,
            'email' => 'history-match@example.test',
        ]);
        return $submissionId;
    }
}
