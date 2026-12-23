#!/usr/bin/env python3
"""Проверка смены ключей и восстановления из резервной копии на отдельной копии стенда.

Запуск из корня проекта:  python3 scripts/restore_check.py

Скрипт поднимает вторую, временную копию стенда: свои тома, порты 18080 и 18025, свой журнал удалений.
На ней он создаёт два вымышленных бюджета, меняет ключи, делает резервную копию, удаляет один аккаунт,
восстанавливает копию двумя способами (только базу; базу вместе с сервисом ключей) и проверяет,
что удалённое не вернулось, а остальное читается. В конце временная копия стирается вместе с томами.

Основной стенд и его данные не затрагиваются. Нужны Python 3, docker compose и собранный образ сервера
(docker compose build). Все адреса, названия и суммы вымышлены.
"""
import os
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import uuid

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import smoke_api as http  # noqa: E402  общие помощники: браузер с cookie, письма, проверки

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
COMPOSE = ['docker', 'compose', '-p', 'budget-plan-check', '-f', 'compose.yaml', '-f', 'scripts/restore-check.compose.yaml']
USER = f'{os.getuid()}:{os.getgid()}'
PASSWORD = http.PASSWORD
http.API = 'http://localhost:18080'
http.MAIL = 'http://localhost:18025'
check = http.check


def compose(*args, required=True):
    result = subprocess.run(COMPOSE + list(args), cwd=ROOT, capture_output=True, text=True)
    if required and result.returncode != 0:
        print('ОТКАЗ команды:', ' '.join(args))
        print((result.stdout + result.stderr)[-3000:])
        raise SystemExit(1)
    return result


def artisan(*args, required=True):
    """Служебная команда в отдельном контейнере: работает и при остановленном сервере."""
    return compose('run', '--rm', '-T', '--user', USER, 'api', 'php', 'artisan', *args, required=required)


def script(name, *args):
    """Скрипт из каталога scripts, направленный на временную копию стенда."""
    env = dict(os.environ, COMPOSE=' '.join(COMPOSE))
    return subprocess.run([os.path.join(ROOT, 'scripts', name), *args], cwd=ROOT, env=env, capture_output=True, text=True)


def wait_for_server():
    for _ in range(120):
        try:
            if urllib.request.urlopen(http.API + '/up', timeout=2).status == 200:
                return
        except (urllib.error.URLError, OSError):
            pass
        time.sleep(1)
    print('ОТКАЗ: сервер временной копии не отвечает')
    raise SystemExit(1)


def start_server():
    compose('start', 'api')
    wait_for_server()
    # Счётчики попыток входа лежат в базе этой копии: сценарий входит чаще, чем разрешено за минуту.
    artisan('cache:clear')


def login(address, password=PASSWORD):
    browser = http.Browser()
    browser.request('GET', '/sanctum/csrf-cookie')
    status, _, _ = browser.request('POST', '/api/login', {'email': address, 'password': password})
    return browser, status


def commit(browser, form):
    _, budget, _ = browser.request('GET', '/api/budget')
    status, body, _ = browser.request('POST', '/api/budget/documents',
                                      {'form': form, 'stateVersion': budget['stateVersion'], 'requestKey': str(uuid.uuid4())})
    return status, body


def everything(browser):
    """Всё, что владелец видит в своём бюджете."""
    seen = {}
    for path in ('/api/budget', '/api/budget/documents', '/api/budget/documents/1', '/api/budget/documents/2',
                 '/api/budget/draft', '/api/budget/digest?kind=all', '/api/budget/dashboard'):
        status, body, _ = browser.request('GET', path)
        seen[path] = (status, body)
    return seen


def prepare():
    """Два вымышленных бюджета: у А два листа и черновик, у Б один лист."""
    a, address_a = http.account('a')
    _, budget, _ = a.request('GET', '/api/budget')
    today = budget['today']
    status, body, _ = a.request('PUT', '/api/budget/tree', {'stateVersion': budget['stateVersion'], 'mainEnvelopeId': 'main', 'nodes': [
        http.envelope('main', 'Продукты'), http.envelope('goal', 'Отпуск', 'future'), http.envelope('a', 'Дом'),
        http.envelope('b', 'Резерв', 'reserve'),
    ]})
    first, _ = commit(a, {'type': 'initial', 'date': today, 'rows': [http.row('main'), http.row('goal'), http.row('a'), http.row('b')]})
    income = lambda amount, place, source: {'source': source, 'amount': amount, 'place': place, 'kind': 'income', 'alreadyCredited': True}
    second, _ = commit(a, {'type': 'full', 'date': today,
                           'receipts': [income('30 000', 'bank', 'Работа'), income('5 000', 'cash', 'Подработка')],
                           'rows': [http.row('main', '20000', '20000', bank='30000'), http.row('goal', '5000', '5000'),
                                    http.row('a', '6000'), http.row('b', '4000')]})
    draft, _, _ = a.request('PUT', '/api/budget/draft', {'draft': {'note': 'Продукты на неделю'}})
    check(status == 200 and first == 201 and second == 201 and draft == 200, 'А: конверты, два листа и черновик')

    b, address_b = http.account('b')
    _, budget, _ = b.request('GET', '/api/budget')
    status, _, _ = b.request('PUT', '/api/budget/tree', {'stateVersion': budget['stateVersion'], 'mainEnvelopeId': 'main',
                                                         'nodes': [http.envelope('main', 'Соседский счёт'), http.envelope('garden', 'Сад')]})
    first, _ = commit(b, {'type': 'initial', 'date': today, 'rows': [http.row('main', bank='7000'), http.row('garden')]})
    check(status == 200 and first == 201, 'Б: конверты и один лист')
    return (a, address_a), (b, address_b), today


def rotate_keys(a, b):
    """Смена ключей на работающем сервере и смена ключей данных при остановленном приёме запросов."""
    seen_a, seen_b = everything(a), everything(b)
    result = artisan('keys:rotate')
    check('Ключи бюджетов сменены, данные читаются: бюджетов 2, листов 3.' in result.stdout, 'ключи обоих бюджетов сменены на работающем сервере')
    check(everything(a) == seen_a and everything(b) == seen_b, 'после смены ключей оба владельца видят то же самое')

    refused = artisan('keys:reencrypt', required=False)
    check(refused.returncode != 0 and 'Сначала остановите приём запросов' in refused.stdout,
          'смена ключей данных без остановки приёма запросов отклонена')
    artisan('down')
    status, _, _ = a.request('GET', '/api/budget')
    result = artisan('keys:reencrypt')
    artisan('up')
    check(status == 503 and 'Записи перешифрованы новыми ключами данных и читаются: бюджетов 2, листов 3.' in result.stdout,
          'ключи данных сменены при остановленном приёме запросов')
    check(everything(a) == seen_a and everything(b) == seen_b, 'после перешифровки оба владельца видят то же самое')
    status, body = commit(b, {'type': 'quick', 'date': seen_b['/api/budget'][1]['today'],
                              'receipts': [{'source': 'Работа', 'amount': '1 000', 'place': 'bank', 'kind': 'income', 'alreadyCredited': False}],
                              'rows': [{'envelopeId': 'main', 'plus': '1000', 'transfer': '1000'}]})
    check(status == 201 and body['number'] == 2, 'Б: после смены ключей новый лист записан')


def restored(backup, with_keys, expected):
    """Восстанавливает копию и возвращает вывод скрипта восстановления."""
    result = script('restore.sh', backup, *(['--with-keys'] if with_keys else []))
    if result.returncode != 0:
        print(result.stdout[-3000:], result.stderr[-3000:])
    check(result.returncode == 0 and 'База восстановлена.' in result.stdout and expected in result.stdout
          and ('Сервис ключей восстановлен.' in result.stdout) == with_keys, f'копия восстановлена, журнал удалений применён: {expected}')
    return result.stdout


def after_restore(address_a, address_b, address_c, b_old, seen_b, label):
    """После восстановления: удалённый А не вернулся, Б читается как на момент копии."""
    start_server()
    _, status = login(address_a)
    check(status == 422, f'{label}: удалённый аккаунт А не вернулся')
    status, _, _ = b_old.request('GET', '/api/budget')
    check(status == 401, f'{label}: сессии, возвращённые копией, завершены')
    _, status = login(address_b, 'brand new password')
    b, status_old = login(address_b)
    check(status == 422 and status_old == 200, f'{label}: у Б действует пароль на момент копии')
    seen = everything(b)
    check(seen == seen_b, f'{label}: Б видит свой бюджет как на момент копии')
    _, status = login(address_c)
    check(status == 422, f'{label}: аккаунт, созданный после копии, в неё не попал')
    return b


def main():
    backup = tempfile.mkdtemp(prefix='budget-plan-check-')
    compose('down', '-v', '--remove-orphans', required=False)
    try:
        compose('up', '-d', 'db', 'keys', 'mail', 'api')
        artisan('migrate', '--force')
        wait_for_server()
        print('Временная копия стенда поднята.')

        (a, address_a), (b, address_b), today = prepare()
        rotate_keys(a, b)

        # Резервная копия. В неё попадает всё: оба бюджета, сессии, ключи.
        seen_b = everything(b)
        result = script('backup.sh', backup)
        sizes = [os.path.getsize(os.path.join(backup, name)) for name in ('db.dump', 'keys.snap')]
        check(result.returncode == 0 and min(sizes) > 1000, f'резервная копия сделана (база {sizes[0]} байт, ключи {sizes[1]} байт)')
        with open(os.path.join(backup, 'db.dump'), 'rb') as dump:
            content = dump.read()
        check(all(mark.encode() not in content for mark in ('Продукты', 'Соседский счёт', 'Подработка', 'Продукты на неделю')),
              'в копии базы нет открытых названий')

        # После копии: А удаляет аккаунт, Б меняет пароль и добавляет лист, появляется В.
        status, _, _ = a.request('DELETE', '/api/account', {'current_password': PASSWORD})
        check(status == 200, 'А: аккаунт удалён после копии')
        status, _, _ = b.request('PUT', '/api/password', {'current_password': PASSWORD, 'password': 'brand new password'})
        added, _ = commit(b, {'type': 'quick', 'date': today,
                              'receipts': [{'source': 'Работа', 'amount': '2 000', 'place': 'bank', 'kind': 'income', 'alreadyCredited': False}],
                              'rows': [{'envelopeId': 'main', 'plus': '2000', 'transfer': '2000'}]})
        check(status == 200 and added == 201, 'Б: после копии сменён пароль и добавлен лист')
        artisan('cache:clear')
        _, address_c = http.account('c')
        ledger = compose('exec', '-T', 'api', 'cat', '/var/lib/budget-plan/deletions.jsonl').stdout
        check(ledger.count('\n') == 1 and 'example.test' not in ledger and 'deletedAt' in ledger,
              'в журнале удалений одна строка без адреса почты')

        # Способ 1: восстановлена только база. Ключ А уничтожен, его строки нечем прочитать.
        compose('stop', 'api')
        refused = script('restore.sh', backup + '-нет')
        before = artisan('budgets:verify', required=False)
        check(refused.returncode != 0 and before.returncode == 0 and 'бюджетов 2, листов 3.' in before.stdout,
              'восстановление из несуществующей копии отклонено, бюджеты Б и В читаются')
        out = restored(backup, False, 'Возвращённых аккаунтов удалено: 1. Возвращённых ключей уничтожено: 0.')
        check('Прочитано без ошибок: бюджетов 1, листов 2.' in out, 'после восстановления читается бюджет Б с двумя листами, как в копии')
        b = after_restore(address_a, address_b, address_c, b, seen_b, 'только база')

        # Способ 2: восстановлены и база, и сервис ключей. Ключ А вернулся бы вместе с копией.
        compose('stop', 'api')
        out = restored(backup, True, 'Возвращённых аккаунтов удалено: 1. Возвращённых ключей уничтожено: 1.')
        check('Прочитано без ошибок: бюджетов 1, листов 2.' in out, 'после восстановления с ключами читается только бюджет Б')
        b = after_restore(address_a, address_b, address_c, b, seen_b, 'база и ключи')
        again = artisan('deletions:apply')
        check('Возвращённых аккаунтов удалено: 0. Возвращённых ключей уничтожено: 0.' in again.stdout, 'повторное применение журнала ничего не меняет')

        # Тот же адрес после всего этого начинает с пустого бюджета.
        artisan('cache:clear')
        fresh = http.Browser()
        fresh.request('GET', '/sanctum/csrf-cookie')
        fresh.request('POST', '/api/register', {'email': address_a, 'password': PASSWORD})
        link = http.mail_link(address_a, http.re.escape(http.API) + r'/api/email/verify/\S+')
        http.Browser(origin=None).request('GET', link)
        fresh.request('POST', '/api/login', {'email': address_a, 'password': PASSWORD})
        status, body, _ = fresh.request('GET', '/api/budget')
        check(status == 200 and body['tree'] == [] and body['documents']['count'] == 0, 'А: тот же адрес получает новый пустой бюджет')

        print(f'Готово: {http.checks} проверок пройдено.')
    finally:
        compose('down', '-v', '--remove-orphans', required=False)
        shutil.rmtree(backup, ignore_errors=True)
        print('Временная копия стенда и резервная копия стёрты.')


if __name__ == '__main__':
    main()
