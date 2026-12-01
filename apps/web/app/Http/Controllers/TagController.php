<?php

namespace App\Http\Controllers;

use App\Models\Tag;
use App\Models\TelegramAccount;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TagController extends Controller
{
    public function store(Request $request, TelegramAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:80'],
        ]);

        $name = trim($data['name']);
        $exists = Tag::query()
            ->where('telegram_account_id', $account->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name, 'UTF-8')])
            ->exists();

        if ($exists) {
            return back()->withErrors(['name' => "Tag '{$name}' sudah ada pada akun ini."]);
        }

        try {
            Tag::create([
                'telegram_account_id' => $account->id,
                'name' => $name,
            ]);
        } catch (UniqueConstraintViolationException|QueryException) {
            return back()->withErrors(['name' => "Tag '{$name}' sudah ada pada akun ini."]);
        }

        return redirect()->route('groups.index', $account)->with('status', "Tag '{$name}' ditambahkan.");
    }

    public function destroy(TelegramAccount $account, Tag $tag): RedirectResponse
    {
        $name = $tag->name;
        $tag->delete();

        return redirect()->route('groups.index', $account)->with('status', "Tag '{$name}' dihapus.");
    }
}
