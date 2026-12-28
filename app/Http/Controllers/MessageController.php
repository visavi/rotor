<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\MessageRequest;
use App\Models\Dialogue;
use App\Models\File;
use App\Models\Flood;
use App\Models\Message;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class MessageController extends Controller
{
    /**
     * Главная страница
     */
    public function index(#[CurrentUser] User $me): View
    {
        $lastMessage = Dialogue::query()
            ->select(
                'author_id',
                DB::raw('max(message_id) as message_id'),
                DB::raw('sum(case when reading then 0 else 1 end) as unread_count')
            )
            ->where('user_id', $me->id)
            ->groupBy('author_id');

        $messages = Message::query()
            ->select('d.*', 'm.text', 'd2.unread_count', 'd3.reading as recipient_read')
            ->from('messages as m')
            ->join('dialogues as d', 'd.message_id', 'm.id')
            ->joinSub($lastMessage, 'd2', static function (JoinClause $join) {
                $join->on('d.message_id', 'd2.message_id');
            })
            ->leftJoin('dialogues as d3', function ($join) {
                $join->on('d.user_id', 'd3.author_id')
                    ->whereColumn('d.message_id', 'd3.message_id');
            })
            ->where('d.user_id', $me->id)
            ->with('author')
            ->orderByDesc('d.created_at')
            ->orderByDesc('d.id')
            ->paginate(setting('privatpost'));

        return view('messages/index', compact('messages'));
    }

    /**
     * Диалог
     */
    public function talk(string $login, #[CurrentUser] User $me): View
    {
        if (is_numeric($login)) {
            $user = (new User())->setAttribute('id', $login);
        } else {
            $user = User::findByLoginOrFail($login);
        }

        if ($user->id === $me->id) {
            abort(200, __('messages.empty_dialogue'));
        }

        $messages = Message::query()
            ->select('d.*', 'm.id', 'm.text', 'd2.reading as recipient_read')
            ->from('messages as m')
            ->join('dialogues as d', 'd.message_id', 'm.id')
            ->leftJoin('dialogues as d2', function ($join) {
                $join->on('d.user_id', 'd2.author_id')
                    ->whereColumn('d.message_id', 'd2.message_id');
            })
            ->where('d.user_id', $me->id)
            ->where('d.author_id', $user->id)
            ->orderByDesc('d.created_at')
            ->orderByDesc('d.id')
            ->with('user', 'author', 'files')
            ->paginate(setting('privatpost'));

        Dialogue::query()
            ->where('user_id', $me->id)
            ->where('author_id', $user->id)
            ->where('reading', 0)
            ->update(['reading' => 1]);

        $files = File::query()
            ->pending(Message::$morphName, $me->id)
            ->ordered()
            ->get();

        $countMessages = $me->getCountNewMessages();
        $view = $user->id ? 'messages/talk' : 'messages/talk_system';

        return view($view, compact('messages', 'user', 'files', 'countMessages'));
    }

    /**
     * Отправка сообщений
     */
    public function send(MessageRequest $request, Flood $flood, #[CurrentUser] User $me): RedirectResponse
    {
        $user = $request->recipient();

        if (! $user) {
            abort(404, __('validator.user'));
        }

        $message = $user->sendMessage($me, $request->validated('msg'));

        File::query()
            ->pending(Message::$morphName, $me->id)
            ->update(['relate_id' => $message->id]);

        $flood->saveState();

        return redirect('messages/talk/' . $user->login)
            ->with('success', __('messages.success_sent'));
    }

    /**
     * Удаление переписки
     */
    public function delete(int $uid, Request $request, #[CurrentUser] User $me): RedirectResponse
    {
        $page = $request->integer('page', 1);

        $dialogues = Dialogue::query()
            ->where('user_id', $me->id)
            ->where('author_id', $uid)
            ->get();

        // Непрочитанные удалять нельзя: иначе сообщение исчезнет, не дойдя до адресата
        $error = match (true) {
            $dialogues->isEmpty()          => __('messages.empty_dialogue'),
            $me->getCountNewMessages() > 0 => __('messages.unread_messages'),
            default                        => null,
        };

        if ($error) {
            return redirect('messages?page=' . $page)
                ->withErrors($error);
        }

        foreach ($dialogues as $dialogue) {
            $dialogue->delete();
        }

        return redirect('messages?page=' . $page)
            ->with('success', __('messages.success_deleted'));
    }

    /**
     * New messages
     */
    public function newMessages(Request $request, #[CurrentUser] User $me): Response
    {
        if (! $request->ajax()) {
            return redirect()->route('home');
        }

        $countMessages = Dialogue::query()
            ->where('user_id', $me->id)
            ->where('reading', 0)
            ->count();

        if ($countMessages) {
            $dialogues = Dialogue::query()
                ->select(
                    'author_id',
                    DB::raw('max(created_at) as last_created_at')
                )
                ->selectRaw('count(*) as cnt')
                ->where('user_id', $me->id)
                ->where('reading', 0)
                ->with('author')
                ->groupBy('author_id')
                ->orderByDesc('last_created_at')
                ->limit(3)
                ->get();

            if ($dialogues->isNotEmpty()) {
                $view = view('messages/_new', compact('dialogues'))->render();

                return response()->json([
                    'success'       => true,
                    'dialogues'     => $view,
                    'countMessages' => $countMessages,
                ]);
            }
        }

        return response()->json(['success' => false]);
    }
}
