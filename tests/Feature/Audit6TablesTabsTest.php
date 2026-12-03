<?php

namespace Tests\Feature;

/** Audit area 6: tab names are unambiguous among live tabs. */
class Audit6TablesTabsTest extends PosApiTestCase
{
    public function test_duplicate_live_tab_name_is_refused_case_insensitively(): void
    {
        $r = $this->signIn('Kerry');
        $r->postJson('/api/tabs/create', ['tab_name' => 'Bar Seat'])->assertOk();
        $r->postJson('/api/tabs/create', ['tab_name' => 'bar seat'])
            ->assertStatus(409)->assertJsonPath('code', 'TAB_NAME_TAKEN');
        $r->postJson('/api/tabs/create', ['tab_name' => 'Bar Seat 2'])->assertOk();
    }

    public function test_tab_name_required(): void
    {
        $this->signIn('Kerry')->postJson('/api/tabs/create', ['tab_name' => '  '])->assertStatus(400);
    }
}
