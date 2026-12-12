<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Models\Survey;
use App\Models\SurveyResponse;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\CreatesTestData;
use Tests\TestCase;

class DashboardPollingTest extends TestCase
{
    use CreatesTestData;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database', 'medsurvey.dashboard_polling.enabled' => true]);
    }

    public function test_conditional_request_checks_session_without_extending_lifetime(): void
    {
        $user = $this->userWithRole('admin', ['tenantId' => Tenant::create(['name' => 'A'])->id]);
        $this->signIn($user);
        $first = $this->version()->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');
        $tag = $first->headers->get('ETag');
        $lastActivity = now()->subMinute()->getTimestamp();
        DB::table('sessions')->where('user_id', $user->id)->update(['last_activity' => $lastActivity]);
        $this->version($tag)->assertStatus(304)->assertHeader('X-Dashboard-Scope', $first->headers->get('X-Dashboard-Scope'));
        $this->assertSame($lastActivity, (int) DB::table('sessions')->where('user_id', $user->id)->value('last_activity'));

        DB::table('sessions')->where('user_id', $user->id)->update(['last_activity' => now()->subDay()->getTimestamp()]);
        $this->version($tag)->assertUnauthorized()->assertHeaderMissing('ETag');
    }

    public function test_department_and_tenant_versions_are_private_and_follow_writes(): void
    {
        $a = Tenant::create(['name' => 'A']);
        $b = Tenant::create(['name' => 'B']);
        $head = $this->userWithRole('head_of_department', ['tenantId' => $a->id, 'department' => 'A1']);
        $survey = Survey::create(['title' => 'A Survey', 'description' => '', 'tenantId' => $a->id]);
        $other = Survey::create(['title' => 'B Survey', 'description' => '', 'tenantId' => $b->id]);
        $this->signIn($head);

        $tag = $this->version()->assertNoContent()->headers->get('ETag');
        $this->response($survey, 'A2');
        $this->response($other, 'A1');
        $this->version($tag)->assertStatus(304);
        $response = $this->response($survey, 'A1');
        $tag = $this->version($tag)->assertNoContent()->headers->get('ETag');
        $ticket = Ticket::create(['responseId' => $response->id, 'tenantId' => $a->id, 'department' => 'A1',
            'description' => 'Fixture', 'patientName' => 'Synthetic', 'priority' => 'low']);
        $tag = $this->version($tag)->assertNoContent()->headers->get('ETag');
        $ticket->delete();
        $tag = $this->version($tag)->assertNoContent()->headers->get('ETag');
        Settings::create(['tenantId' => $a->id, 'data' => []]);
        $tag = $this->version($tag)->assertNoContent()->headers->get('ETag');
        $survey->update(['title' => 'Renamed']);
        $this->version($tag)->assertNoContent();
    }

    public function test_scope_changes_and_revocations_take_precedence_over_etag(): void
    {
        $a = Tenant::create(['name' => 'A']);
        $b = Tenant::create(['name' => 'B']);
        $user = $this->userWithRole('head_of_department', ['tenantId' => $a->id, 'department' => 'A1']);
        $this->signIn($user);
        $first = $this->version()->assertNoContent();
        $tag = $first->headers->get('ETag');

        $user->update(['tenantId' => $b->id, 'department' => 'B1']);
        $moved = $this->version($tag)->assertNoContent();
        $this->assertNotSame($first->headers->get('X-Dashboard-Scope'), $moved->headers->get('X-Dashboard-Scope'));
        $tag = $moved->headers->get('ETag');
        $user->update(['role' => 'staff']);
        $this->version($tag)->assertForbidden()->assertHeaderMissing('ETag');
        $user->givePermissionTo('reports.view');
        $this->version($tag)->assertNoContent();
        $user->revokePermissionTo('reports.view');
        $this->version($tag)->assertForbidden()->assertHeaderMissing('ETag');
        $user->update(['role' => 'head_of_department']);
        $user->update(['isActive' => false]);
        $this->version($tag)->assertForbidden()->assertHeaderMissing('ETag');
        $user->update(['isActive' => true]);
        $b->update(['isActive' => false]);
        $this->version($tag)->assertForbidden()->assertHeaderMissing('ETag');
        $b->update(['isActive' => true]);
        $user->update(['password' => bcrypt('Different456!')]);
        $this->version($tag)->assertUnauthorized()->assertHeaderMissing('ETag');
        $user->delete();
        $this->version($tag)->assertForbidden()->assertHeaderMissing('ETag');
    }

    private function signIn(User $user): void
    {
        $login = $this->post('/login', ['username' => $user->username, 'password' => 'Password123!'])->assertRedirect();
        $cookie = $login->getCookie(config('session.cookie'), false);
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $page = $this->get('/dashboard/reports')->assertOk();
        $cookie = $page->getCookie(config('session.cookie'), false);
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    private function version(?string $etag = null): TestResponse
    {
        $headers = ['Accept' => 'application/json'];
        if ($etag !== null) {
            $headers['If-None-Match'] = $etag;
        }

        return $this->get('/dashboard/_version/reports', $headers);
    }

    private function response(Survey $survey, string $department): SurveyResponse
    {
        return SurveyResponse::create([
            'surveyId' => $survey->id, 'tenantId' => $survey->tenantId, 'department' => $department,
            'answers' => [], 'overallScore' => 50, 'submittedAt' => now(),
        ]);
    }
}
