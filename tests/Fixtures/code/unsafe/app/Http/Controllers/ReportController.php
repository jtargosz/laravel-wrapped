<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as SymfonyProcess;

class ReportController
{
    public function sql(Request $request, string $sort)
    {
        $id = $request->input('id');

        User::whereRaw("id = $id")->get();
        DB::select('select * from users where email = '.$request->input('email'));
        User::query()->orderByRaw($sort.' desc')->get();
        DB::table('users')->selectRaw("count(*) as total, {$request->column}")->get();
        DB::statement(sprintf('drop table %s', $request->input('table')));
        User::query()->whereRaw($request->input('filter'))->get();
        DB::raw("lower($sort)");

        // Reported at the line of the call, not where the chain starts.
        DB::table('users')
            ->where('active', true)
            ->whereRaw("role = '$sort'")
            ->get();

        DB::connection('reports')->select("select * from orders order by {$sort}");
    }

    public function massAssignment(Request $request, User $user)
    {
        User::create($request->all());
        $user->update(request()->all());
        $user->fill($request->except('role'))->save();
        Post::firstOrCreate(['slug' => 'x'], $request->input());
        Comment::insert(\Request::all());
    }

    public function unguarded(Request $request, User $user)
    {
        $user->forceFill($request->all())->save();
        User::forceCreate(request()->all());
        Model::unguard();
    }

    public function commands(Request $request, string $path, string $branch, string $host, string $dir, string $tmp)
    {
        exec('convert '.$path.' out.png');
        shell_exec("git log {$branch}");
        system(sprintf('ping -c 1 %s', $host));
        $listing = `ls $dir`;
        Process::run('tar -czf backup.tgz '.$request->input('dir'));
        Process::path(base_path())->timeout(60)->run("du -sh $dir");
        SymfonyProcess::fromShellCommandline('rm -rf '.$tmp);
        Process::command("git checkout $branch")->run();
    }

    public function unserialize(Request $request, string $payload, string $data)
    {
        unserialize($request->cookie('cart'));
        unserialize($payload, ['allowed_classes' => true]);
        unserialize(base64_decode($data));
    }
}
