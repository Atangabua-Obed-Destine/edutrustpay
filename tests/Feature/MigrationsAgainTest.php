<?php

namespace Tests\Feature;

use App\Models\Body;
use App\Models\IndicatorDataset;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * MySQL keeps a column that was added even when the migration then stops, and
 * running it again ended with "Duplicate column name": an update of the live
 * server that stopped half-way had to be repaired by hand.
 */
class MigrationsAgainTest extends TestCase
{
    use RefreshDatabase;

    private const ASKED = ['awaiting_reply', 'asked_who', 'asked_note', 'asked_at', 'asked_by', 'reply_by'];

    private function again(string $name): void
    {
        (require database_path("migrations/$name.php"))->up();
    }

    public function test_an_added_column_that_is_there_already_is_left_as_it_is(): void
    {
        $this->again('2026_12_25_000010_add_earlier_answers_to_findings');
        $this->again('2026_12_25_000020_keep_changes_to_follow_ups');
        $this->again('2026_12_25_000021_let_a_question_wait_for_a_reply');
        $this->again('2026_12_25_000030_statistics_by_panel_and_over_months');

        $this->assertTrue(Schema::hasColumns('findings', ['earlier_answers', ...self::ASKED]));
        $this->assertTrue(Schema::hasColumn('compliance_cases', 'history'));
        $this->assertTrue(Schema::hasColumn('indicator_datasets', 'sector') && Schema::hasColumn('indicators', 'over_months'));
    }

    public function test_one_that_stopped_after_its_first_columns_goes_on_from_there(): void
    {
        // Asked, but not yet by whom nor until when; and the statistics with the first of their two columns.
        Schema::table('findings', fn (Blueprint $t) => $t->dropConstrainedForeignId('asked_by'));
        Schema::table('findings', fn (Blueprint $t) => $t->dropColumn('reply_by'));
        Schema::table('indicators', fn (Blueprint $t) => $t->dropColumn('over_months'));
        $body = Body::create(['name' => 'Health service', 'type' => 'health_service', 'sector' => 'health']);
        $form = IndicatorDataset::withoutBodyScope()->create(['body_id' => $body->id, 'name_en' => 'Monthly', 'name_fr' => 'Mensuel', 'code' => 'M', 'period_type' => 'monthly']);
        IndicatorDataset::withoutBodyScope()->whereKey($form->id)->update(['sector' => null]);

        $this->again('2026_12_25_000021_let_a_question_wait_for_a_reply');
        $this->again('2026_12_25_000030_statistics_by_panel_and_over_months');

        $this->assertTrue(Schema::hasColumns('findings', self::ASKED));
        $this->assertContains(['asked_by'], array_column(Schema::getForeignKeys('findings'), 'columns'));
        $this->assertTrue(Schema::hasColumn('indicators', 'over_months'));
        $this->assertSame('health', $form->fresh()->sector);
    }

    /** The column was made and its link to the people was not: a separate step on MySQL. */
    public function test_a_column_without_its_link_gets_the_link(): void
    {
        Schema::table('findings', fn (Blueprint $t) => $t->dropForeign(['asked_by']));
        $this->assertNotContains(['asked_by'], array_column(Schema::getForeignKeys('findings'), 'columns'));

        $this->again('2026_12_25_000021_let_a_question_wait_for_a_reply');

        $this->assertContains(['asked_by'], array_column(Schema::getForeignKeys('findings'), 'columns'));
    }

    /** An older console updated in one go: this step runs today's code before the warehouse tables are made. */
    public function test_the_past_of_moved_schools_is_brought_along_before_there_are_warehouses(): void
    {
        [$old, $new] = [Body::create(['name' => 'Old', 'type' => 'diocese']), Body::create(['name' => 'New', 'type' => 'diocese'])];
        $school = \App\Models\Institution::withoutBodyScope()->create(['body_id' => $new->id, 'name' => 'Moved', 'type' => 'secondary', 'system' => 'edutrustshsm']);
        $liaison = \App\Models\User::create(['name' => 'Liaison', 'email' => 'liaison@example.test', 'password' => 'liaison-pass-1', 'role' => 'body_admin', 'body_id' => $old->id, 'institution_id' => $school->id]);
        Schema::drop('product_matches');

        $this->again('2026_12_25_000013_bring_the_past_of_moved_schools_along');

        $this->assertSame($new->id, $liaison->fresh()->body_id);
    }
}
