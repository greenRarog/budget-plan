#!/usr/bin/env python3
"""Сквозная проверка работающего сервера по HTTP: регистрация, письмо, подтверждение, вход, бюджет.

Запуск после `docker compose up -d`:  python3 scripts/smoke_api.py
Адреса и пароли вымышлены и создаются заново при каждом запуске. Нужны Python 3 и docker compose:
две вещи скрипт делает в контейнере сервера — проверяет, что сервер работает не от root,
и сбрасывает счётчики попыток входа перед шагом с удалением аккаунта.
"""
import http.cookiejar
import concurrent.futures
import uuid
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

API = 'http://localhost:8080'
MAIL = 'http://localhost:8025'
ORIGIN = 'http://localhost:3000'
PASSWORD = 'correct horse battery'
checks = 0


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Browser:
    """Один браузер: свои cookie, запросы с адреса интерфейса."""

    def __init__(self, origin=ORIGIN):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect)
        self.origin = origin

    def cookie(self, name):
        return next((c for c in self.jar if c.name == name), None)

    def request(self, method, path, body=None, csrf=True, headers=None, raw=False):
        url = path if path.startswith('http') else API + path
        data = None if body is None else json.dumps(body).encode()
        request = urllib.request.Request(url, data=data, method=method)
        request.add_header('Accept', 'application/json')
        if self.origin:
            request.add_header('Origin', self.origin)
        if data is not None:
            request.add_header('Content-Type', 'application/json')
        token = self.cookie('XSRF-TOKEN')
        if csrf and token is not None:
            request.add_header('X-XSRF-TOKEN', urllib.parse.unquote(token.value))
        for name, value in (headers or {}).items():
            request.add_header(name, value)
        try:
            response = self.opener.open(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        if raw:
            # Файл: байты как есть.
            return response.status, response.read(), response.headers
        text = response.read().decode()
        try:
            payload = json.loads(text) if text else None
        except ValueError:
            payload = text
        return response.status, payload, response.headers


def check(condition, label):
    global checks
    if not condition:
        print('ОТКАЗ:', label)
        sys.exit(1)
    checks += 1
    print('  ок:', label)


def in_server(*command):
    """Команда в контейнере сервера: для того немногого, чего по HTTP не узнать и не сделать."""
    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    # От имени владельца каталога проекта, а не root: команда может писать в backend/storage.
    return subprocess.run(['docker', 'compose', 'exec', '-T', '--user', f'{os.getuid()}:{os.getgid()}', 'api', *command],
                          capture_output=True, text=True, cwd=root)


def reset_attempt_counters():
    """Сценарий входит под одним адресом чаще пяти раз в минуту. Ограничение не ослабляется: сбрасываются счётчики."""
    if in_server('php', 'artisan', 'cache:clear').returncode != 0:
        print('  счётчики попыток сбросить не удалось, жду минуту')
        time.sleep(61)


def mail_link(address, pattern):
    """Ждёт письмо на адрес в почтовой заглушке и достаёт из него ссылку."""
    query = urllib.parse.urlencode({'query': 'to:' + address})
    for _ in range(40):
        with urllib.request.urlopen(f'{MAIL}/api/v1/search?{query}', timeout=10) as response:
            messages = json.load(response)['messages']
        if messages:
            with urllib.request.urlopen(f"{MAIL}/api/v1/message/{messages[0]['ID']}", timeout=10) as response:
                text = json.load(response)['Text']
            found = re.search(pattern, text)
            if found:
                return found.group(0).rstrip(').]')
        time.sleep(0.25)
    print('ОТКАЗ: письмо не пришло на', address)
    sys.exit(1)


def account(name):
    address = f'{name}-{uuid.uuid4().hex[:10]}@example.test'
    browser = Browser()
    status, _, headers = browser.request('GET', '/sanctum/csrf-cookie')
    check(status == 204 and browser.cookie('XSRF-TOKEN') is not None, f'{name}: метка защиты от подделки получена')
    cookies = headers.get_all('Set-Cookie') or []
    session = next(c for c in cookies if not c.startswith('XSRF-TOKEN'))
    check('httponly' in session.lower() and 'samesite=lax' in session.lower(), f'{name}: cookie сессии недоступна скриптам')

    status, _, _ = browser.request('POST', '/api/register', {'email': address, 'password': PASSWORD}, csrf=False)
    check(status == 419, f'{name}: регистрация без метки отклонена')
    status, body, _ = browser.request('POST', '/api/register', {'email': address, 'password': PASSWORD})
    check(status == 202, f'{name}: регистрация принята')

    status, body, _ = browser.request('POST', '/api/login', {'email': address, 'password': PASSWORD})
    check(status == 200 and body == {'email': address, 'emailVerified': False}, f'{name}: вход до подтверждения')
    status, body, _ = browser.request('GET', '/api/budget')
    check(status == 403, f'{name}: бюджет закрыт до подтверждения email')

    link = mail_link(address, re.escape(API) + r'/api/email/verify/\S+')
    status, _, headers = Browser(origin=None).request('GET', link)
    check(status == 302 and headers['Location'] == ORIGIN + '/login?verified=ok', f'{name}: ссылка из письма подтверждает адрес')
    return browser, address


def envelope(node_id, name, kind='current'):
    return {'id': node_id, 'kind': 'envelope', 'name': name, 'parentId': None, 'type': kind, 'archived': False}


def row(node_id, plus='', transfer='', bank=None):
    confirmed = {'status': 'confirmed'}
    return {'envelopeId': node_id, 'cash': confirmed,
            'bank': confirmed if bank is None else {'status': 'entered', 'amount': bank},
            'plus': plus, 'transfer': transfer, 'withdrawals': []}


def together(browser, bodies):
    """Отправляет запросы одновременно, как двойное нажатие или две вкладки."""
    with concurrent.futures.ThreadPoolExecutor(len(bodies)) as pool:
        return list(pool.map(lambda body: browser.request('POST', '/api/budget/documents', body), bodies))


def documents(a, b, budget):
    """Листы на вымышленных суммах: одна фиксация при одновременных нажатиях, изменение и удаление последнего."""
    today, version = budget['today'], budget['stateVersion']
    status, body, _ = a.request('PUT', '/api/budget/tree', {'stateVersion': version, 'mainEnvelopeId': 'main', 'nodes': [
        envelope('main', 'Продукты'), envelope('goal', 'Отпуск', 'future'), envelope('a', 'Дом'), envelope('b', 'Резерв', 'reserve'),
    ]})
    check(status == 200 and [node['id'] for node in body['tree']] == ['main', 'goal', 'a', 'b'], 'А: конверты сохранены')
    version = body['stateVersion']
    initial = {'type': 'initial', 'date': today, 'rows': [row('main'), row('goal'), row('a'), row('b')]}
    status, body, _ = a.request('POST', '/api/budget/documents',
                                {'form': initial, 'stateVersion': version, 'requestKey': str(uuid.uuid4())})
    check(status == 201 and body['number'] == 1, 'А: начальная ревизия зафиксирована')
    version = body['stateVersion']

    income = lambda amount, place, source: {'source': source, 'amount': amount, 'place': place, 'kind': 'income',
                                            'alreadyCredited': True}
    sheet = {'type': 'full', 'date': today,
             'receipts': [income('30 000', 'bank', 'Работа'), income('5 000', 'cash', 'Подработка')],
             'rows': [row('main', '20000', '20000', bank='30000'), row('goal', '5000', '5000'), row('a', '6000'), row('b', '4000')]}
    status, body, _ = a.request('POST', '/api/budget/documents/preview', {'form': sheet})
    check(status == 200 and body['valid'] and body['document']['actions']['withdrawFromAtm'] == 500000,
          'А: предпросмотр листа — снять в банкомате 5 000')

    # Шаг раскладки — 100 ₽. В настройках банкомат выдаёт только 5 000 и 1 000: мелкие купюры получают разменом.
    def with_cash(first, second, atm=None):
        form = dict(sheet, rows=[row('main', '20000', '20000', bank='30000'), row('goal', '5000', '5000'),
                                 row('a', first), row('b', second)])
        return form if atm is None else dict(form, notes={'atmDenominations': atm, 'released': {}, 'receipts': {}})
    status, body, _ = a.request('POST', '/api/budget/documents/preview', {'form': with_cash('6300', '3700')})
    notes = body['plan']['notes'] if status == 200 and body['valid'] else {}
    check(notes.get('atmWithdraw') == {'1000': 5}
          and notes.get('exchange') == {'give': {'1000': 1}, 'receive': {'500': 1, '200': 2, '100': 1}}
          and 'exchange_needed' in {issue['code'] for issue in notes.get('issues', [])},
          'А: суммы в сотнях — банкомат без мелких купюр, 1 000 ₽ уходит на размен')
    # В листе названы все шесть номиналов: банкомат выдаёт и купюры 200 и 100 ₽, размен не нужен.
    status, body, _ = a.request('POST', '/api/budget/documents/preview',
                                {'form': with_cash('6300', '3700', [5000, 2000, 1000, 500, 200, 100])})
    notes = body['plan']['notes'] if status == 200 and body['valid'] else {}
    check(notes.get('atmWithdraw') == {'2000': 1, '1000': 2, '500': 1, '200': 2, '100': 1} and notes.get('exchange') is None,
          'А: суммы в сотнях — банкомат выдаёт и купюры 200 и 100 ₽')
    status, body, _ = a.request('POST', '/api/budget/documents/preview', {'form': with_cash('6350', '3650')})
    check(status == 200 and not body['valid'] and body['plan'] is None
          and {item['code'] for item in body['violations']} == {'cash_not_multiple_of_step'},
          'А: наличные с полтинником купюрами не раскладываются')

    # Восемь одновременных нажатий «Зафиксировать» с одной меткой запроса.
    key = str(uuid.uuid4())
    answers = together(a, [{'form': sheet, 'stateVersion': version, 'requestKey': key}] * 8)
    statuses = sorted(status for status, _, _ in answers)
    check(statuses == [200] * 7 + [201] and {body['number'] for _, body, _ in answers} == {2},
          f'А: восемь одновременных нажатий создали один лист ({statuses})')
    status, body, _ = a.request('GET', '/api/budget/documents')
    check(status == 200 and len(body['documents']) == 2 and body['documents'][1]['income'] == 3500000,
          'А: в истории один лист с доходом 35 000')
    status, body, _ = a.request('GET', '/api/budget')
    totals = {node['id']: node['totals'] for node in body['tree']}
    check(totals['main']['bankPlan'] == 2000000 and totals['a']['cashPlan'] == 600000 and body['total']['cashPlan'] == 1000000,
          'А: остатки увеличились один раз')
    version = body['stateVersion']

    # Восемь вкладок с одним и тем же состоянием фиксируют разные листы: проходит один.
    quick = {'type': 'quick', 'date': today, 'receipts': [income('1 000', 'cash', 'Подработка')],
             'rows': [{'envelopeId': 'a', 'plus': '1000', 'transfer': '0'}]}
    answers = together(a, [{'form': quick, 'stateVersion': version, 'requestKey': str(uuid.uuid4())} for _ in range(8)])
    statuses = sorted(status for status, _, _ in answers)
    check(statuses == [201] + [409] * 7, f'А: из восьми одновременных вкладок прошла одна, остальные предупреждены ({statuses})')
    status, body, _ = a.request('GET', '/api/budget')
    check(body['documents']['count'] == 3 and body['tree'][2]['totals']['cashPlan'] == 700000, 'А: добавлен ровно один быстрый лист')
    version = body['stateVersion']

    status, body, _ = a.request('PUT', '/api/budget/documents/2',
                                {'form': sheet, 'stateVersion': version, 'requestKey': str(uuid.uuid4())})
    check(status == 409 and body['code'] == 'document_immutable', 'А: прежний лист изменить нельзя')
    quick['receipts'][0]['amount'] = '2 000'
    quick['rows'][0]['plus'] = '2000'
    status, body, _ = a.request('PUT', '/api/budget/documents/3',
                                {'form': quick, 'stateVersion': version, 'requestKey': str(uuid.uuid4())})
    check(status == 200 and body['number'] == 3, 'А: последний лист изменён')
    version = body['stateVersion']
    status, body, _ = a.request('GET', '/api/budget')
    check(body['documents']['count'] == 3 and body['tree'][2]['totals']['cashPlan'] == 800000, 'А: остатки пересчитаны по новой версии')
    status, body, _ = a.request('DELETE', '/api/budget/documents/3', {'stateVersion': version, 'requestKey': str(uuid.uuid4())})
    check(status == 200, 'А: последний лист удалён')
    status, body, _ = a.request('GET', '/api/budget')
    check(body['documents']['count'] == 2 and body['tree'][2]['totals']['cashPlan'] == 600000, 'А: остатки вернулись')

    draft = {'form': quick, 'cursor': {'row': 0, 'column': 'plus'}}
    status, _, _ = a.request('PUT', '/api/budget/draft', {'draft': draft})
    status_read, body, _ = a.request('GET', '/api/budget/draft')
    check(status == 200 and status_read == 200 and body['draft'] == draft, 'А: черновик сохранён и прочитан без изменений')

    status, body, _ = b.request('GET', '/api/budget/documents')
    check(status == 200 and body['documents'] == [], 'Б: чужих листов не видит')
    status, _, _ = b.request('GET', '/api/budget/documents/2')
    status_draft, body, _ = b.request('GET', '/api/budget/draft')
    check(status == 404 and status_draft == 200 and body['draft'] is None, 'Б: чужой лист и черновик по номеру недоступны')

    reports(a, b, today)
    pdf(a, b, today)


def deletion(a, address, b):
    """Удаление аккаунта А: данных и сессий нет, сосед не задет, тот же адрес начинает с пустого бюджета."""
    phone = Browser()
    phone.request('GET', '/sanctum/csrf-cookie')
    status, _, _ = phone.request('POST', '/api/login', {'email': address, 'password': PASSWORD})
    check(status == 200, 'А: вторая сессия на другом устройстве')
    _, neighbour, _ = b.request('GET', '/api/budget')

    status, body, _ = a.request('DELETE', '/api/account', {'current_password': 'wrong password 1'})
    check(status == 422 and 'current_password' in body['errors'], 'А: удаление с неверным паролем отклонено')
    status, _, _ = a.request('DELETE', '/api/account', {'current_password': PASSWORD}, csrf=False)
    status_budget, body, _ = a.request('GET', '/api/budget')
    check(status == 419 and status_budget == 200 and body['documents']['count'] == 2, 'А: удаление без метки отклонено, бюджет на месте')

    status, body, _ = a.request('DELETE', '/api/account', {'current_password': PASSWORD})
    check(status == 200 and body == {'message': 'Аккаунт и все его данные удалены.'}, 'А: аккаунт удалён')
    statuses = [a.request('GET', '/api/me')[0], a.request('GET', '/api/budget')[0], phone.request('GET', '/api/budget')[0],
                phone.request('GET', '/api/budget/documents/1/pdf', raw=True)[0]]
    check(statuses == [401] * 4, f'А: все сессии прекращены ({statuses})')
    again = Browser()
    again.request('GET', '/sanctum/csrf-cookie')
    status, _, _ = again.request('POST', '/api/login', {'email': address, 'password': PASSWORD})
    check(status == 422, 'А: прежний пароль больше не подходит')
    status, body, _ = b.request('GET', '/api/budget')
    check(status == 200 and body == neighbour, 'Б: бюджет соседа не изменился')

    status, _, _ = again.request('POST', '/api/register', {'email': address, 'password': PASSWORD})
    link = mail_link(address, re.escape(API) + r'/api/email/verify/\S+')
    status_link, _, headers = Browser(origin=None).request('GET', link)
    check(status == 202 and status_link == 302 and headers['Location'] == ORIGIN + '/login?verified=ok',
          'А: тот же адрес зарегистрирован заново')
    status, _, _ = again.request('POST', '/api/login', {'email': address, 'password': PASSWORD})
    _, body, _ = again.request('GET', '/api/budget')
    status_list, listed, _ = again.request('GET', '/api/budget/documents')
    status_old, _, _ = again.request('GET', '/api/budget/documents/1')
    _, draft, _ = again.request('GET', '/api/budget/draft')
    check(status == 200 and body['stateVersion'] == 1 and body['tree'] == [] and body['documents']['count'] == 0
          and status_list == 200 and listed['documents'] == [] and status_old == 404 and draft == {'draft': None},
          'А: новый бюджет пуст, прежних конвертов, листов и черновика нет')
    status, _, _ = again.request('DELETE', '/api/account', {'current_password': PASSWORD})
    check(status == 200, 'А: новый аккаунт тоже удалён')


def pdf(a, b, today):
    """PDF на живом сервере. Что написано в файле, по словам проверяют тесты сервера; здесь — сам путь по HTTP."""
    year, month = int(today[:4]), int(today[5:7])
    files = {
        '/api/budget/documents/2/pdf': f'list-2-{today}.pdf',
        f'/api/budget/digest/pdf?kind=month&year={year}&index={month}': f'otchet-{year}-{month:02d}.pdf',
        f'/api/budget/digest/pdf?kind=quarter&year={year}&index={(month + 2) // 3}': f'otchet-{year}-kv{(month + 2) // 3}.pdf',
        f'/api/budget/digest/pdf?kind=year&year={year}': f'otchet-{year}.pdf',
        '/api/budget/digest/pdf?kind=all': 'otchet-vse-vremya.pdf',
        '/api/budget/blank/pdf': 'blank.pdf',
    }
    answers = {path: a.request('GET', path, raw=True) for path in files}
    check(all(status == 200 and data[:5] == b'%PDF-' and data.rstrip()[-5:] == b'%%EOF' and len(data) > 8000
              and headers.get('Content-Type') == 'application/pdf'
              and headers.get('Content-Disposition') == f'attachment; filename="{files[path]}"'
              for path, (status, data, headers) in answers.items()),
          'А: PDF листа, четырёх отчётов и бланка получены, имена файлов без личных данных')
    check(all(headers.get('Cache-Control') == 'no-store, private' and headers.get('Access-Control-Expose-Headers') == 'Content-Disposition'
              for _, _, headers in answers.values()), 'PDF нельзя кэшировать, имя файла доступно интерфейсу')
    check(all(b'example.test' not in data for _, data, _ in answers.values()), 'в файлах PDF нет почты владельца')
    status, data, _ = a.request('GET', '/api/budget/digest/pdf?kind=week', raw=True)
    status_far, far, _ = a.request('GET', '/api/budget/documents/9/pdf', raw=True)
    check(status == 422 and status_far == 404 and b'%PDF' not in data + far, 'А: PDF за произвольный период и несуществующего листа нет')
    status, data, _ = b.request('GET', '/api/budget/documents/2/pdf', raw=True)
    status_own, own, _ = b.request('GET', '/api/budget/blank/pdf', raw=True)
    check(status == 404 and b'%PDF' not in data and status_own == 200 and own[:5] == b'%PDF-',
          'Б: PDF чужого листа недоступен, свой бланк получен')
    guest, typed = Browser(), Browser(origin=None)
    statuses = [guest.request('GET', path, raw=True)[0] for path in files]
    # Адрес набран прямо в строке браузера: запрос «за страницей» и не со страницы интерфейса.
    statuses += [typed.request('GET', path, raw=True, headers={'Accept': 'text/html'})[0] for path in files]
    check(statuses == [401] * 12, f'гость PDF не получает, и это отказ, а не ошибка сервера ({statuses})')
    status, _, _ = a.request('POST', '/api/budget/blank/pdf', {})
    check(status == 405, 'PDF только читается')


def reports(a, b, today):
    """Отчёты по двум листам А: начальная ревизия с нулями и раскладка 30 000 в банк плюс 5 000 наличными."""
    year, month = int(today[:4]), int(today[5:7])
    status, body, headers = a.request('GET', '/api/budget/digest?kind=all')
    check(status == 200 and body['income'] == 3500000 and body['allocated'] == 3500000
          and [(item['source'], item['amount']) for item in body['sources']] == [('Работа', 3000000), ('Подработка', 500000)],
          'А: отчёт за всё время — доход и источники')
    check(headers.get('Cache-Control') == 'no-store, private', 'отчёт нельзя кэшировать')
    check(body['consumption']['known'] and body['consumption']['plan'] == 0 and body['closing']['total']['plan'] == 3500000
          and body['balanceChange'] == 3500000, 'А: отчёт за всё время — расход ноль, итог сходится с остатками')
    check(sum(item['amount'] for item in body['allocatedByEnvelope']) == body['allocated']
          and [item['name'] for item in body['allocatedByEnvelope']] == ['Продукты', 'Отпуск', 'Дом', 'Резерв'],
          'А: выделенное по конвертам в сумме равно выделенному')
    status, month_body, _ = a.request('GET', f'/api/budget/digest?kind=month&year={year}&index={month}')
    check(status == 200 and month_body['income'] == 3500000 and len(month_body['documents']) == 2, 'А: отчёт за текущий месяц')
    status, empty, _ = a.request('GET', f'/api/budget/digest?kind=year&year={year - 1}')
    check(status == 200 and empty['income'] == 0 and empty['documents'] == [] and not empty['consumption']['known']
          and empty['closing'] is None, 'А: прошлый год пуст, данных о расходе нет')
    statuses = [a.request('GET', '/api/budget/digest?' + query)[0] for query in
                ('kind=week', f'kind=month&year={year}&index=13', f'kind=quarter&year={year}&index=5', 'kind=year')]
    check(statuses == [422] * 4, f'А: произвольных периодов нет ({statuses})')

    status, body, _ = a.request('GET', '/api/budget/dashboard')
    _, budget, _ = a.request('GET', '/api/budget')
    check(status == 200 and len(body['timeline']) == 2 and body['timeline'][1]['total']['plan'] == 3500000
          and body['timeline'][1]['saved']['plan'] == 400000, 'А: ход накоплений по листам')
    check(all(sum(item[key] for item in body['byType']) == budget['total'][key]
              for key in ('cashPlan', 'cashExact', 'bankPlan', 'bankExact')), 'А: деньги по видам сходятся с итогом бюджета')

    status, body, _ = b.request('GET', '/api/budget/digest?kind=all')
    status_board, board, _ = b.request('GET', '/api/budget/dashboard')
    check(status == 200 and body['range'] is None and body['sources'] == [] and body['allocatedByEnvelope'] == []
          and status_board == 200 and board['timeline'] == [], 'Б: чужих отчётов не видит')


def main():
    plain = Browser(origin=None)
    status, _, _ = plain.request('GET', '/up')
    check(status == 200, 'сервер отвечает')
    # Рабочие процессы сервера (их родитель — процесс № 1) не должны идти от root.
    workers = [line.split() for line in in_server('ps', '-eo', 'uid,ppid,comm').stdout.splitlines()[1:]]
    workers = [uid for uid, parent, name in workers if parent == '1' and name == 'apache2']
    check(len(workers) > 0 and '0' not in workers, f'сервер бюджета работает не от root ({sorted(set(workers))})')
    # Если минуту назад шли другие проверки, счётчики попыток входа уже наполовину израсходованы.
    reset_attempt_counters()

    status, _, headers = Browser().request('OPTIONS', '/api/login', headers={'Access-Control-Request-Method': 'POST'})
    check(headers.get('Access-Control-Allow-Origin') == ORIGIN and headers.get('Access-Control-Allow-Credentials') == 'true',
          'запросы с адреса интерфейса разрешены')
    status, _, headers = Browser(origin='http://evil.example.test').request(
        'OPTIONS', '/api/login', headers={'Access-Control-Request-Method': 'POST'})
    # Сервер называет только адрес интерфейса: браузер чужого сайта такой ответ не примет.
    check(headers.get('Access-Control-Allow-Origin') in (None, ORIGIN), 'запросы с чужого сайта не разрешены')

    a, address_a = account('a')
    status, body, headers = a.request('GET', '/api/budget')
    check(status == 200 and body['stateVersion'] == 1, 'А: бюджет открыт после подтверждения')
    check(headers.get('Cache-Control') == 'no-store, private', 'ответ с данными нельзя кэшировать')
    check(headers.get('X-Powered-By') is None, 'сервер не сообщает версию PHP')
    status, body, _ = a.request('PUT', '/api/budget/settings',
                                {'stateVersion': 1, 'timezone': 'Asia/Omsk', 'atmDenominations': [5000, 1000]})
    check(status == 200 and body['stateVersion'] == 2
          and body['settings'] == {'timezone': 'Asia/Omsk', 'atmDenominations': [5000, 1000]}, 'А: настройки сохранены')
    status, body, _ = a.request('PUT', '/api/budget/settings',
                                {'stateVersion': 1, 'timezone': 'UTC', 'atmDenominations': [500]})
    check(status == 409 and body['code'] == 'state_conflict', 'А: устаревшее изменение из второй вкладки отклонено')

    b, _ = account('b')
    status, body, _ = b.request('GET', '/api/budget')
    check(status == 200 and body['stateVersion'] == 1 and body['tree'] == []
          and body['settings'] == {'timezone': 'Europe/Moscow', 'atmDenominations': [5000, 2000, 1000, 500, 200, 100]},
          'Б: видит только свой бюджет')
    status, body, _ = a.request('GET', '/api/budget')
    check(status == 200 and body['settings']['timezone'] == 'Asia/Omsk', 'А: бюджет не изменился после действий Б')

    status, _, _ = a.request('POST', '/api/budget/settings', {'stateVersion': 2}, csrf=False)
    check(status in (405, 419), 'А: изменение без метки отклонено')
    stolen = {c.name: c.value for c in a.jar}
    status, _, _ = a.request('POST', '/api/logout')
    check(status == 200, 'А: выход')
    thief = Browser()
    status, _, _ = thief.request('GET', '/api/budget', headers={'Cookie': '; '.join(f'{k}={v}' for k, v in stolen.items())})
    check(status == 401, 'А: старые cookie после выхода не работают')

    fresh = Browser()
    fresh.request('GET', '/sanctum/csrf-cookie')
    status, _, _ = fresh.request('POST', '/api/login', {'email': address_a, 'password': 'wrong password 1'})
    check(status == 422, 'А: неверный пароль отклонён')
    status, _, _ = fresh.request('POST', '/api/login', {'email': address_a, 'password': PASSWORD})
    check(status == 200, 'А: повторный вход')
    status, body, _ = fresh.request('GET', '/api/budget')
    check(status == 200 and body['stateVersion'] == 2, 'А: данные на месте после повторного входа')

    documents(fresh, b, body)
    reset_attempt_counters()
    deletion(fresh, address_a, b)

    print(f'Готово: {checks} проверок пройдено.')


if __name__ == '__main__':
    main()
