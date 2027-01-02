<?php

namespace Tests\Unit\Todos;

use App\Models\User;
use App\Support\Todos\TodoAssignableUserLabel;
use Illuminate\Support\Collection;
use Tests\TestCase;

class TodoAssignableUserLabelTest extends TestCase
{
    public function test_first_name_labels_disambiguate_duplicate_first_names(): void
    {
        $amitK = tap(new User([
            'name' => 'Amit Kumar',
            'first_name' => 'Amit',
            'last_name' => 'Kumar',
        ]), fn (User $user) => $user->id = 1);
        $amitS = tap(new User([
            'name' => 'Amit Sharma',
            'first_name' => 'Amit',
            'last_name' => 'Sharma',
        ]), fn (User $user) => $user->id = 2);
        $ravi = tap(new User([
            'name' => 'Ravi',
            'first_name' => 'Ravi',
            'last_name' => '',
        ]), fn (User $user) => $user->id = 3);

        $labels = TodoAssignableUserLabel::labelsFor(new Collection([$amitK, $amitS, $ravi]));

        $this->assertSame('Amit K.', $labels[1]);
        $this->assertSame('Amit S.', $labels[2]);
        $this->assertSame('Ravi', $labels[3]);
    }
}