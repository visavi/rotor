<?php

namespace Deployer;

require 'recipe/laravel.php';

set('default_stage', 'production');
set('keep_releases', 5); // Max releases
set('default_timeout', null);

// Project repository
set('repository', 'git@github.com:visavi/rotor.git');

add('shared_files', []);
add('shared_dirs', [
    'public/uploads',
]);

// Подпапки загрузок сайт создаёт сам — писать нужно в корень uploads
add('writable_dirs', [
    'public/uploads',
]);

// Деплой и php-fpm работают под одним пользователем: ACL не нужен, хватает 755
set('writable_mode', 'chmod');

// Hosts
host('production')
    ->setHostname('hostname')
    ->set('remote_user', 'www-data')
    ->set('deploy_path', '/var/www/rotor');

// Tasks
task('build', function () {
    runLocally('npm ci');
    runLocally('npm run build');
    upload('public/build/', '{{release_path}}/public/build/');
});

after('artisan:migrate', artisan('module:migrate'));
// Ссылки на файлы модулей нужны до переключения: иначе, пока чистятся старые
// релизы, стили и скрипты модулей отдают 404
before('deploy:symlink', artisan('module:sync'));
// И после: кеш модулей общий, до переключения его мог заполнить старый релиз
before('deploy:success', artisan('module:sync'));
after('deploy:success', 'artisan:queue:restart');
after('deploy:update_code', 'build');
after('deploy:failed', 'deploy:unlock');
