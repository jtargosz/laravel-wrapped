<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreUserRequest;
use App\Models\Cart;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\LazyCollection;

class ReportController
{
    private const COLUMN = 'email';

    public function sql(Request $request, array $ids, array $columns, string $email)
    {
        $id = $request->integer('id');

        User::whereRaw('id = ?', [$id])->get();
        DB::select('select * from users where email = :email', ['email' => $email]);
        User::query()->orderByRaw('created_at desc')->get();
        DB::table('users')->selectRaw('count(*) as total, '.self::COLUMN)->groupBy('role')->get();
        User::query()->whereRaw('id in ('.implode(',', array_fill(0, count($ids), '?')).')', $ids)->get();
        User::query()->whereRaw('score > '.(int) $request->input('min'))->get();
        DB::raw('lower(name)');
        DB::table('users')->select($columns)->get();
        DB::table('users')->where('id', $id)->update(['name' => $request->input('name')]);
        User::query()->whereRaw($this->scopeSql())->get();

        // Real-app regressions (BookStack, Koel): SQL with placeholders from a
        // builder, and identifiers that come from the model.
        $sub = DB::table('joint_permissions')->where('role_id', $id);
        DB::table('pages')->selectRaw("EXISTS({$sub->toSql()})", $sub->getBindings())->get();
        $user = new User;
        User::query()->whereRaw($user->getTable().'.id = ?', [$id])->get();
        User::query()->orderByRaw("{$user->qualifyColumn('created_at')} desc")->get();

        // A builder reached through a connection is not raw SQL.
        DB::connection('reports')->table('orders')->select($columns)->get();
        DB::connection('reports')->select('select * from orders where id = ?', [$id]);
    }

    public function massAssignment(StoreUserRequest $request, User $user)
    {
        User::create($request->validated());
        $user->update($request->only(['name', 'email']));
        $user->fill($request->safe()->except('role'))->save();
        Post::create(['title' => $request->input('title')]);
        collect([1, 2])->all();

        // Real-app regressions (Pixelfed, Monica): validators, a request made
        // for an internal call, and the own create() of a RegisterController.
        Validator::make($request->all(), ['name' => 'required']);
        validator()->make($request->all(), ['name' => 'required']);
        Request::create('/api/users', 'POST', $request->all());
        $this->create($request->all());

        // Collections of the input are not models.
        Collection::make($request->all())->only(['name', 'email']);
        LazyCollection::make($request->all());
        EloquentCollection::make($request->all());
    }

    private function create(array $data): User
    {
        return User::create(['name' => $data['name']]);
    }

    public function unguarded(StoreUserRequest $request, User $user, array $attributes)
    {
        $user->forceFill(['email_verified_at' => now()])->save();
        User::forceCreate($request->validated());
        Model::unguarded(fn () => User::create($attributes));
    }

    public function commands(string $path, string $dir, string $command)
    {
        exec('convert '.escapeshellarg($path).' out.png');
        shell_exec('git rev-parse HEAD');
        Process::run(['tar', '-czf', 'backup.tgz', $dir]);
        system('php artisan queue:restart');
        passthru(escapeshellcmd($command));
        $version = `git --version`;
        Process::command(['git', 'checkout', $dir])->run();
        Process::timeout(60)->command('php artisan queue:restart')->run();
    }

    public function unserialize(string $payload)
    {
        unserialize($payload, ['allowed_classes' => false]);
        unserialize($payload, ['allowed_classes' => [Cart::class]]);
        unserialize('a:0:{}');
    }

    private function scopeSql(): string
    {
        return 'active = 1';
    }
}
