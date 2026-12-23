<?php
namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

final class ProvidelabsBackupAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['providelabs-backup.enabled'=>true, 'cache.default'=>'array', 'session.driver'=>'array']);
    }

    private function encoder(): User
    {
        $user = new User();
        $user->forceFill(['id'=>999999, 'role'=>'encoder']);
        return $user;
    }

    public function test_guest_cannot_access_backup_management(): void
    {
        $this->get('/admin/backups')->assertRedirect();
    }

    public function test_encoder_cannot_access_any_backup_endpoint(): void
    {
        $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        $this->actingAs($this->encoder())->get('/admin/backups')->assertForbidden();
        $this->post('/admin/backups', ['kind'=>'full'])->assertForbidden();
        $this->post('/admin/backups/'.$id.'/download')->assertForbidden();
        $this->delete('/admin/backups/'.$id)->assertForbidden();
    }

    public function test_download_is_not_a_get_route(): void
    {
        $this->actingAs($this->encoder())->get('/admin/backups/aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee/download')->assertStatus(405);
    }

    public function test_disabled_module_blocks_admin(): void
    {
        config(['providelabs-backup.enabled'=>false]);
        $user = new User();
        $user->forceFill(['id'=>999998,'role'=>'admin']);
        $this->actingAs($user)->get('/admin/backups')->assertStatus(503);
    }
}
