<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** Choosing the role (employee / admin) from the Windows user form. */
class UserRoleTest extends ApiTestCase
{
    public function test_admin_creates_an_administrator(): void
    {
        $this->asAdmin('POST', '/api/user/register', [
            'usr_nom' => 'gerant', 'usr_pas' => 'secret', 'usr_pntg' => 1, 'usr_lemp' => 1, 'usr_role' => 'admin',
        ])->assertOk()->assertJsonPath('user.usr_role', 'admin');
        $this->legacyApi('POST', '/api/user/login', ['usr_nom' => 'gerant', 'usr_pas' => 'secret', 'device_name' => 'pc'])
            ->assertOk()->assertJsonPath('usr_role', 'admin');
    }

    public function test_admin_promotes_and_demotes_an_employee(): void
    {
        $data = ['usr_no' => 8, 'usr_nom' => 'autre', 'usr_pntg' => 2, 'usr_lemp' => 2];
        $this->asAdmin('POST', '/api/user/update', $data + ['usr_role' => 'admin'])->assertOk()->assertJsonPath('user.usr_role', 'admin');
        $this->asAdmin('POST', '/api/user/update', $data + ['usr_role' => 'employee'])->assertOk()->assertJsonPath('user.usr_role', 'employee');
    }

    public function test_last_admin_cannot_be_demoted(): void
    {
        $this->asAdmin('POST', '/api/user/update', ['usr_no' => 9, 'usr_nom' => 'chef', 'usr_pntg' => 1, 'usr_lemp' => 1, 'usr_role' => 'employee'])
            ->assertStatus(409)->assertJsonPath('code', 'last_admin');
        $this->assertSame('admin', DB::table('users')->where('usr_no', 9)->value('usr_role'));
    }
}
