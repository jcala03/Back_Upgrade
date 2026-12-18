<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Http\Request;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$manifest = json_decode(file_get_contents(__DIR__.'/mercedes.json'), true, 512, JSON_THROW_ON_ERROR);
if (count($manifest['products']) !== 30 || array_sum(array_map(fn ($p) => count($p['variants']), $manifest['products'])) !== 91) {
    throw new RuntimeException('Manifest count mismatch');
}
$admin = App\Models\User::where('email', 'jcano@upgradecolombia.com')->firstOrFail();
if (!$admin->hasPermission('products.create') || !$admin->hasPermission('products.delete')) {
    throw new RuntimeException('Administrator permission missing');
}
$preserve = ['migrations','users','user_capabilities','password_reset_tokens','personal_access_tokens','sessions','push_subscriptions','branches','business_settings','employees','employee_branch_assignments','employee_work_schedules','employee_schedule_overrides'];
$tables = array_map(fn ($r) => array_values((array) $r)[0], DB::select('SHOW TABLES'));
$targets = array_values(array_diff($tables, $preserve));
$foreign = DB::select('SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL');
$generated = [];
foreach (DB::select("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%GENERATED%'") as $column) {
    $generated[$column->TABLE_NAME][] = $column->COLUMN_NAME;
}
function restoreRows(string $table, array $rows): void {
    global $generated;
    $rows = array_map(fn ($row) => array_diff_key($row, array_flip($generated[$table] ?? [])), $rows);
    foreach (array_chunk($rows,25) as $chunk) { DB::table($table)->insert($chunk); }
}
foreach ($foreign as $key) {
    if (in_array($key->TABLE_NAME, $preserve) && in_array($key->REFERENCED_TABLE_NAME, $targets)) {
        throw new RuntimeException('Preserved data depends on reset table');
    }
}
foreach (DB::select('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') as $row) {
    if (in_array($row->TABLE_NAME, $targets) && $row->ENGINE !== 'InnoDB') {
        throw new RuntimeException('Non-transactional target table');
    }
}
function operation(string $controller, array $payload): array {
    global $admin, $app;
    $request = Request::create('/api/admin/catalog-reset', 'POST', $payload);
    $app->instance('request', $request);
    $request->setUserResolver(fn () => $admin);
    Illuminate\Support\Facades\Auth::setUser($admin);
    return $app->make('App\\Http\\Controllers\\Api\\'.$controller)->store($request)->getData(true)['data'];
}
function loadCatalog(array $manifest): array {
    $brand = operation('VehicleBrandController', ['name'=>'Mercedes-Benz','is_active'=>true]);
    $fields = [];
    foreach (['RAM GB', 'Almacenamiento GB'] as $index => $name) {
        $fields[] = ['name'=>$name,'type'=>'number','scope'=>'variant','is_required'=>false,'is_active'=>true,'filter_unit'=>'GB','sort_order'=>$index+1];
    }
    $screen = operation('ProductCategoryController', ['name'=>'Multimedia Mercedes-Benz','is_active'=>true,'requires_oem_compatibility'=>false,'fields'=>$fields]);
    $camera = operation('ProductCategoryController', ['name'=>'Cámaras para Mercedes-Benz','is_active'=>true,'requires_oem_compatibility'=>false,'fields'=>[]]);
    $models = [];
    $prefixes = ['CLA'=>'CLA','GLA'=>'GLA','GLK'=>'GLK','GLE'=>'GLE','ML'=>'ML','SLK'=>'SLK','SLC'=>'SLC','A'=>'Clase A','B'=>'Clase B','C'=>'Clase C','E'=>'Clase E','S'=>'Clase S'];
    $results = [];
    foreach ($manifest['products'] as $entry) {
        $modelId = null;
        if (!$entry['camera']) {
            $vehicle = explode('Mercedes-Benz ', $entry['name'], 2)[1];
            foreach ($prefixes as $prefix=>$label) {
                if (str_starts_with($vehicle, $prefix)) {
                    if (!isset($models[$label])) {
                        $models[$label] = operation('VehicleModelController', ['name'=>$label,'vehicle_brand_id'=>$brand['id'],'is_active'=>true])['id'];
                    }
                    $modelId = $models[$label];
                    break;
                }
            }
            if (!$modelId) { throw new RuntimeException('Unrecognized vehicle'); }
        }
        $compat = ['vehicle_brand_id'=>$brand['id'],'vehicle_model_id'=>$modelId];
        $variants = [];
        foreach ($entry['variants'] as $index=>$v) {
            $attributes = array_filter($v['attributes'], fn ($x) => $x !== null);
            $variants[] = ['sku'=>$v['sku'],'name'=>$v['name'],'price'=>$v['price'],'pricing_mode'=>'manual','attributes'=>$attributes,'specs'=>array_intersect_key($attributes,array_flip(['ram_gb','almacenamiento_gb'])),'is_active'=>true,'is_visible'=>true,'is_default'=>$index===0,'sort_order'=>$index,'compatibility_type'=>'vehicle_specific','vehicle_compatibilities'=>[array_merge($compat,['year_from'=>$v['year_from'],'year_to'=>$v['year_to'],'notes'=>$v['notes']])]];
        }
        $saved = operation('ProductController', ['name'=>$entry['name'],'sku'=>$entry['sku'],'description'=>$entry['description'],'category_id'=>$entry['camera']?$camera['id']:$screen['id'],'price'=>min(array_column($entry['variants'],'price')),'pricing_mode'=>'manual','requires_shipping'=>true,'is_active'=>true,'is_visible'=>false,'is_featured'=>false,'compatibility_type'=>'vehicle_specific','vehicle_compatibilities'=>[$compat],'variants'=>$variants]);
        if (count($saved['variants']) !== count($variants)) { throw new RuntimeException('Variant count mismatch'); }
        foreach ($saved['variants'] as $i=>$variant) {
            if ($variant['sku'] !== $variants[$i]['sku'] || (int)$variant['price'] !== $variants[$i]['price']) { throw new RuntimeException('Price or SKU mismatch'); }
        }
        $results[] = ['id'=>$saved['id'],'sku'=>$saved['sku'],'name'=>$saved['name'],'variants'=>array_map(fn ($v)=>array_intersect_key($v,array_flip(['id','sku','name','price'])), $saved['variants'])];
    }
    if (App\Models\Product::count()!==30 || App\Models\ProductVariant::count()!==91) { throw new RuntimeException('Final count mismatch'); }
    return $results;
}
umask(0077);
$backup = getenv('HOME').'/upgrade79-private-backups/catalog-reset-'.gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(3));
if (!mkdir($backup,0700,true)) { throw new RuntimeException('Backup directory unavailable'); }
if (file_exists(storage_path('framework/down'))) { throw new RuntimeException('Already under maintenance'); }
Artisan::call('down', ['--retry'=>60]);
$destructive = false;
$failure = false;
$snapshots = [];
try {
    if (DB::table('jobs')->count() || DB::table('cache_locks')->count()) { throw new RuntimeException('Active queued work or locks'); }
    foreach ($tables as $table) {
        $snapshots[$table] = array_map(fn ($r)=>(array)$r, DB::table($table)->get()->all());
    }
    $encoded = json_encode($snapshots, JSON_THROW_ON_ERROR);
    file_put_contents($backup.'/database-rows.json.gz', gzencode($encoded,9));
    file_put_contents($backup.'/SHA256SUMS', hash_file('sha256',$backup.'/database-rows.json.gz')."  database-rows.json.gz\n");
    $restored = json_decode(gzdecode(file_get_contents($backup.'/database-rows.json.gz')),true,512,JSON_THROW_ON_ERROR);
    if ($restored !== $snapshots) { throw new RuntimeException('Backup round-trip mismatch'); }
    $schema = [];
    foreach ($tables as $table) { $schema[$table] = (array)DB::selectOne('SHOW CREATE TABLE `'.$table.'`'); }
    file_put_contents($backup.'/schema.json', json_encode($schema, JSON_THROW_ON_ERROR));
    if (!copy(base_path('.env'), $backup.'/backend.env')) { throw new RuntimeException('Environment backup failed'); }
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    DB::beginTransaction();
    foreach ($targets as $table) { DB::table($table)->delete(); }
    foreach ($targets as $table) {
        restoreRows($table, $restored[$table]);
        if (DB::table($table)->count()!==count($restored[$table])) { throw new RuntimeException('Restore rehearsal mismatch'); }
    }
    DB::rollBack();
    DB::statement('SET FOREIGN_KEY_CHECKS=1');
    file_put_contents($backup.'/RESTORE_VERIFIED','Target data restoration rehearsed and rolled back. '.gmdate('c'));
    // Validate the complete catalog through the existing controllers before clearing anything permanently.
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    DB::beginTransaction();
    foreach ($targets as $table) { DB::table($table)->delete(); }
    loadCatalog($manifest);
    DB::rollBack();
    $destructive = true;
    foreach ($targets as $table) { DB::statement('TRUNCATE TABLE `'.$table.'`'); }
    DB::statement('SET FOREIGN_KEY_CHECKS=1');
    $results = DB::transaction(fn () => loadCatalog($manifest));
    if (App\Models\Product::min('id')!==1 || App\Models\Product::max('id')!==30 || App\Models\ProductVariant::min('id')!==1 || App\Models\ProductVariant::max('id')!==91) { throw new RuntimeException('Unexpected ID sequence'); }
    foreach ($foreign as $key) {
        $sql = 'SELECT COUNT(*) AS n FROM `'.$key->TABLE_NAME.'` c LEFT JOIN `'.$key->REFERENCED_TABLE_NAME.'` p ON c.`'.$key->COLUMN_NAME.'`=p.`'.$key->REFERENCED_COLUMN_NAME.'` WHERE c.`'.$key->COLUMN_NAME.'` IS NOT NULL AND p.`'.$key->REFERENCED_COLUMN_NAME.'` IS NULL';
        if ((int)DB::selectOne($sql)->n!==0) { throw new RuntimeException('Foreign key integrity failure'); }
    }
    if (config('product_configurator.products', []) !== []) {
        $env = file_get_contents(base_path('.env'));
        $registration = json_encode(['catalog'=>config('product_configurator.catalog'),'products'=>[]], JSON_THROW_ON_ERROR);
        $line = "PRODUCT_CONFIGURATOR_REGISTRATION='".$registration."'";
        $env = preg_replace('/^PRODUCT_CONFIGURATOR_REGISTRATION=.*$/m', $line, $env, -1, $replaced);
        if ($replaced !== 1 || file_put_contents(base_path('.env'), $env) === false) { throw new RuntimeException('Cannot clear obsolete configurator enrollment'); }
        Artisan::call('config:clear');
    }
    $summary = ['backup'=>$backup,'cleared'=>array_map(fn ($table)=>['table'=>$table,'rows_before'=>count($snapshots[$table]),'rows_after'=>DB::table($table)->count()],$targets),'products'=>$results];
    file_put_contents($backup.'/RESULT.json',json_encode($summary,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
    echo 'RESET_RESULT '.json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if (DB::transactionLevel()) { DB::rollBack(); }
    if ($destructive) {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($targets as $table) { DB::statement('TRUNCATE TABLE `'.$table.'`'); }
        DB::transaction(function () use ($targets,$snapshots) {
            foreach ($targets as $table) { restoreRows($table, $snapshots[$table]); }
        });
        echo 'Original target rows restored from private backup.'.PHP_EOL;
    }
    DB::statement('SET FOREIGN_KEY_CHECKS=1');
    file_put_contents($backup.'/ERROR.txt', (string)$error);
    echo 'RESET_FAILED '.get_class($error).' '.($error instanceof Illuminate\Validation\ValidationException ? json_encode($error->errors()) : ($error instanceof Symfony\Component\HttpKernel\Exception\HttpException ? $error->getMessage() : $error->getCode())).PHP_EOL;
    $failure = true;
} finally {
    if (!$destructive || isset($summary) || $failure) { Artisan::call('up'); }
}
exit($failure ? 1 : 0);
