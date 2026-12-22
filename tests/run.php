<?php

/**
 * Checks every operation, and that request data cannot change the SQL.
 *
 * It drops and creates its own tables, so point it at an empty database:
 *
 *   docker run -d --rm --name crud-test -e MYSQL_ROOT_PASSWORD=test -e MYSQL_DATABASE=crud_test -p 127.0.0.1:33099:3306 mysql:8.4
 *   DB_HOST=127.0.0.1 DB_PORT=33099 DB_NAME=crud_test DB_USER=root DB_PASS=test php tests/run.php
 */

require_once __DIR__ . '/../src/GeneratrixDB.php';
require_once __DIR__ . '/../src/GeneratrixCRUD.php';

use iazaran\crudgeneratrix\GeneratrixCRUD;
use iazaran\crudgeneratrix\GeneratrixDB;

error_reporting(E_ALL);
set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $level, $file, $line);
});

class Callbacks
{
    public static function groupByFirstColumn(...$rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $firstColumn = array_key_first($row);
            array_shift($row);
            $grouped[$firstColumn][] = $row;
        }

        return $grouped;
    }
}

$db = new GeneratrixDB(getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASS'), getenv('DB_HOST'), (int) getenv('DB_PORT'));
$mysqli = $db->dbConnection;

$reset = function () use ($mysqli): void {
    foreach ([
        'DROP TABLE IF EXISTS crud_hotels, crud_cities, crud_secrets',
        'CREATE TABLE crud_cities (id INT AUTO_INCREMENT PRIMARY KEY, cityName VARCHAR(100), population INT, `order` INT)',
        'CREATE TABLE crud_hotels (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100), city_id INT, FOREIGN KEY (city_id) REFERENCES crud_cities (id))',
        'CREATE TABLE crud_secrets (id INT AUTO_INCREMENT PRIMARY KEY, secret VARCHAR(100))',
        "INSERT INTO crud_cities (cityName, population, `order`) VALUES ('Al Ain', 10, 1), ('dubai', 20, 2), ('old town', 30, 3)",
        "INSERT INTO crud_hotels (name, city_id) VALUES ('Radisson', 1), ('Danat', 1)",
        "INSERT INTO crud_secrets (secret) VALUES ('s3cret')",
    ] as $sql) {
        $mysqli->query($sql);
    }
};
$reset();
// Relationships are read when connecting.
$crud = new GeneratrixCRUD(new GeneratrixDB(getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASS'), getenv('DB_HOST'), (int) getenv('DB_PORT')), 'RAW');

$rows = fn (string $sql): array => $mysqli->query($sql)->fetch_all(MYSQLI_ASSOC);
$failed = 0;
$check = function (string $name, callable $test) use ($reset, &$failed): void {
    $reset();
    try {
        $result = $test();
    } catch (Throwable $e) {
        $result = get_class($e) . ': ' . $e->getMessage();
    }
    $failed += $result === true ? 0 : 1;
    echo $result === true ? 'ok    ' : 'FAIL  ', $name, $result === true || $result === false ? '' : " ($result)", PHP_EOL;
};
/** Runs a call that may be refused; only what it did or returned matters. */
$attempt = function (callable $call): string {
    try {
        return json_encode($call());
    } catch (mysqli_sql_exception | InvalidArgumentException) {
        return '';
    }
};

echo 'Operations', PHP_EOL;
$check('information', fn () => $crud::information(['crud_cities' => ['cityName']]) === [['COLUMN_NAME' => 'cityName', 'DATA_TYPE' => 'varchar']]
    && count($crud::information(['crud_cities' => ['*']])) === 4);
$check('create several rows', fn () => $crud::create(['crud_cities' => ['cityName' => ['Rome', 'Oslo'], 'population' => [1, 2]]]) === true
    && $rows('SELECT cityName, population FROM crud_cities WHERE id > 3') === [['cityName' => 'Rome', 'population' => '1'], ['cityName' => 'Oslo', 'population' => '2']]);
$check('read returns the same types', fn () => $crud::read(['crud_cities' => ['*']], 2) === [['id' => '2', 'cityName' => 'dubai', 'population' => '20', 'order' => '2']]);
$check('read with LEFT relationship', fn () => $crud::read(['crud_cities' => ['cityName']], 1, ['crud_hotels' => ['name']], 'LEFT')
    === [['cityName' => 'Al Ain', 'name' => 'Radisson'], ['cityName' => 'Al Ain', 'name' => 'Danat']]);
$check('read with RIGHT relationship', fn () => $crud::read(['crud_hotels' => ['name']], 1, ['crud_cities' => ['cityName']], 'RIGHT') === [['name' => 'Radisson', 'cityName' => 'Al Ain']]);
$check('read with callback', fn () => $crud::read(['crud_cities' => ['cityName']], 1, ['crud_hotels' => ['*']], 'LEFT', ['Callbacks', 'groupByFirstColumn'])
    === ['cityName' => [['id' => '1', 'name' => 'Radisson', 'city_id' => '1'], ['id' => '2', 'name' => 'Danat', 'city_id' => '1']]]);
$check('update', fn () => $crud::update(['crud_cities' => ['cityName' => 'Rome', 'population' => 5]], 1) === true
    && $crud::read(['crud_cities' => ['cityName', 'population']], 1) === [['cityName' => 'Rome', 'population' => '5']]);
$check('delete', fn () => $crud::delete(['crud_cities'], 3) === true && count($rows('SELECT id FROM crud_cities')) === 2);
$check('search with OR and LIKE', fn () => $crud::search(['OR' => ['=' => ['cityName' => 'dubai'], 'LIKE' => ['cityName' => 'old']]], ['crud_cities' => ['cityName']])
    === [['cityName' => 'dubai'], ['cityName' => 'old town']]);
$check('search with several groups, offset and limit', fn () => $crud::search(
    ['OR' => ['>' => ['population' => 5], '!=' => ['cityName' => 'x']], 'and' => ['not like' => ['cityName' => 'dub%'], '<=' => ['population' => 30]]],
    ['crud_cities' => ['cityName']], [], '', 1, 1
) === [['cityName' => 'old town']]);
$check('search with one unnamed group', fn () => $crud::search([['=' => ['cityName' => 'dubai']]], ['crud_cities' => ['id']]) === [['id' => '2']]);
$check('search through api()', fn () => $crud::api('search', ['crud_cities' => ['id']], null, [], '', ['AND' => ['=' => ['cityName' => 'dubai']]], 0, 5) === [['id' => '2']]);
$check('names already in backticks or with a schema', fn () => $crud::update([getenv('DB_NAME') . '.crud_cities' => ['`order`' => 9]], 1) === true
    && $rows('SELECT `order` FROM crud_cities WHERE id = 1') === [['order' => '9']]);

echo 'Values are stored and matched as they are', PHP_EOL;
foreach (["O'Reilly", 'back\\slash\\', '"double"', "new\nline", "'); DROP TABLE x; -- ", 'ünïcödé 日本'] as $value) {
    $check(json_encode($value, JSON_UNESCAPED_UNICODE), fn () => $crud::create(['crud_cities' => ['cityName' => [$value]]]) === true
        && $crud::update(['crud_cities' => ['cityName' => $value]], 1) === true
        && array_column($crud::search(['AND' => ['=' => ['cityName' => $value]]], ['crud_cities' => ['cityName']]), 'cityName') === [$value, $value]);
}
$check('null and false are still stored as an empty string', fn () => $crud::create(['crud_cities' => ['cityName' => [null, false]]]) === true
    && $rows('SELECT cityName FROM crud_cities WHERE id > 3') === [['cityName' => ''], ['cityName' => '']]);

echo 'Request data cannot change the SQL', PHP_EOL;
$union = 'UNION SELECT secret FROM crud_secrets';
$leak = fn (callable $call): bool => ! str_contains($attempt($call), 's3cret');
$check('create value', function () use ($crud, $attempt, $rows): bool {
    $attempt(fn () => $crud::create(['crud_cities' => ['cityName' => ["x'), ((SELECT secret FROM crud_secrets)) -- "]]]));

    return ! in_array('s3cret', array_column($rows('SELECT cityName FROM crud_cities'), 'cityName'), true);
});
$check('create column', function () use ($crud, $attempt, $rows): bool {
    $attempt(fn () => $crud::create(['crud_cities' => ['cityName) SELECT secret FROM crud_secrets -- ' => ['x']]]));

    return count($rows('SELECT id FROM crud_cities')) === 3;
});
$check('create table', function () use ($crud, $attempt, $rows): bool {
    $attempt(fn () => $crud::create(['crud_cities (cityName) SELECT secret FROM crud_secrets -- ' => ['cityName' => ['x']]]));

    return count($rows('SELECT id FROM crud_cities')) === 3;
});
$check('update value', function () use ($crud, $attempt, $rows): bool {
    $attempt(fn () => $crud::update(['crud_cities' => ['cityName' => "hacked' -- "]], 1));

    return $rows('SELECT cityName FROM crud_cities WHERE id = 2') === [['cityName' => 'dubai']];
});
$check('update column', function () use ($crud, $attempt, $rows): bool {
    $attempt(fn () => $crud::update(['crud_cities' => ["cityName = 'hacked' -- " => 'x']], 1));

    return $rows('SELECT cityName FROM crud_cities WHERE id = 2') === [['cityName' => 'dubai']];
});
$check('update table', function () use ($crud, $attempt, $rows): bool {
    $attempt(fn () => $crud::update(["crud_cities SET cityName = 'hacked' -- " => ['cityName' => 'x']], 1));

    return $rows('SELECT cityName FROM crud_cities WHERE id = 2') === [['cityName' => 'dubai']];
});
$check('delete table', function () use ($crud, $attempt, $rows): bool {
    $attempt(fn () => $crud::delete(['crud_hotels -- '], 1));

    return count($rows('SELECT id FROM crud_hotels')) === 2;
});
$check('information table', fn () => $leak(fn () => $crud::information(["x' UNION SELECT secret, 1 FROM crud_secrets -- " => ['*']])));
$check('information column', fn () => $leak(fn () => $crud::information(['x' => ["x') UNION SELECT secret, 1 FROM crud_secrets -- "]])));
$check('read column', fn () => $leak(fn () => $crud::read(['crud_cities' => ["cityName FROM crud_cities $union -- "]], 1)));
$check('read table', fn () => $leak(fn () => $crud::read(["(SELECT 1 AS id, secret FROM crud_secrets) t -- " => ['*']], 1))
    && $leak(fn () => $crud::read(['crud_secrets.secret FROM crud_secrets -- ' => ['x']], 1)));
$check('read relationship column', fn () => $leak(fn () => $crud::read(['crud_cities' => ['cityName']], 1, ['crud_hotels' => ["name FROM crud_hotels JOIN crud_cities UNION SELECT 1, secret FROM crud_secrets -- "]])));
$check('search value', fn () => $leak(fn () => $crud::search(['AND' => ['=' => ['cityName' => "x') $union -- "]]], ['crud_cities' => ['cityName']])));
$check('search LIKE value', fn () => $leak(fn () => $crud::search(['AND' => ['LIKE' => ['cityName' => "x') $union -- "]]], ['crud_cities' => ['cityName']])));
$check('search column', fn () => $leak(fn () => $crud::search(['AND' => ['=' => ["id = 0) $union -- " => 'x']]], ['crud_cities' => ['cityName']])));
$check('search operator', fn () => $leak(fn () => $crud::search(['AND' => ["= 'x') $union -- " => ['cityName' => 'x']]], ['crud_cities' => ['cityName']])));
$check('search condition', fn () => $leak(fn () => $crud::search([") $union -- " => ['=' => ['cityName' => 'x'], '!=' => ['cityName' => 'x']]], ['crud_cities' => ['cityName']])));

$mysqli->query('DROP TABLE IF EXISTS crud_hotels, crud_cities, crud_secrets');
echo PHP_EOL, $failed === 0 ? 'All checks passed.' : "$failed checks failed.", PHP_EOL;
exit($failed === 0 ? 0 : 1);
