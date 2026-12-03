<?php

namespace Tests\Feature;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiDocTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_api_guide_needs_a_login(): void
    {
        $this->get('/webdocapi')->assertRedirect('/login');
    }

    public function test_any_signed_in_user_reads_the_guide_at_this_address(): void
    {
        $this->actingAs($this->userWithRole(Role::TEKNISI))->get('/webdocapi')
            ->assertOk()
            ->assertSee('Dokumentasi API Ticketing')
            ->assertSee('id="1-token"', false)
            ->assertSee(url('/api/v1'))
            ->assertDontSee('https://ticketing.qcnetwork.net')
            ->assertDontSee('CUSTOMER_API_TOKENS');
    }

    public function test_no_menu_links_to_the_guide(): void
    {
        $this->actingAs($this->userWithRole(Role::SPV))->get('/dashboard')->assertOk()->assertDontSee('webdocapi');
    }
}
