<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class NoteListing
{
    /**
     * @return Collection<int, array{id: string, name: string}>
     */
    public function authors(Relation $notes): Collection
    {
        $ids = (clone $notes)->reorder()->pluck('user_id');
        $people = User::query()
            ->whereIn('id', $ids->filter()->unique()->values())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name]);

        if ($ids->contains(null)) {
            $people->prepend(['id' => 'eolas', 'name' => 'Eòlas']);
        }

        return $people->values();
    }

    public function page(Relation $notes, Request $request): LengthAwarePaginator
    {
        $column = $notes->getRelated()->isFillable('recorded_at') || $notes->getRelated()->getTable() === 'file_notes'
            ? 'recorded_at'
            : 'created_at';
        $query = (clone $notes)->reorder()->with('author');
        $author = $request->string('author')->toString();
        $from = $this->day($request, 'noted_from');
        $to = $this->day($request, 'noted_to');
        $text = trim($request->string('note')->toString());

        if ($author === 'eolas') {
            $query->whereNull('user_id');
        } elseif ($author !== '') {
            $query->where('user_id', $author);
        }

        if ($from !== null) {
            $query->whereDate($column, '>=', $from);
        }

        if ($to !== null) {
            $query->whereDate($column, '<=', $to);
        }

        if ($text !== '') {
            $query->where('body', 'like', '%'.addcslashes($text, '%_\\').'%');
        }

        if ($notes->getRelated()->isFillable('pinned')) {
            $query->orderByDesc('pinned');
        }

        return $query->orderByDesc($column)->paginate(5)->withQueryString();
    }

    private function day(Request $request, string $key): ?string
    {
        $value = $request->string($key)->toString();

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
