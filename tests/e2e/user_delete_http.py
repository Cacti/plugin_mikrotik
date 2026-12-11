"""Delete plugin users through the list and confirmation form in a disposable Cacti installation.

Run with PYTHONPATH set to the maintenance core checkout's tests/e2e directory.
"""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
from html.parser import HTMLParser
from pathlib import Path
import shutil

from disposable_http import Browser, installation

USERS_QUERY_HASH = 'ce63249e6cc3d52bc69659a3f32194fe'
# RouterOS user names are usually lowercase and often carry punctuation.
TARGETS = ['alice', 'user@realm', 'first.last', 'a-b', 'a b', 'back\\slash', '<b>"Q\'&</b>']
KEEP = ['KEEPUSER', 'Bob']


class Page(HTMLParser):
    def __init__(self):
        super().__init__()
        self.fields = {}
        self.checkboxes = {}
        self.items = []
        self.in_area = False
        self.in_item = False

    def handle_starttag(self, tag, attrs):
        field = dict(attrs)
        if tag == 'input' and field.get('type') == 'hidden' and 'name' in field:
            self.fields[field['name']] = field.get('value', '')
        if tag == 'input' and field.get('type') == 'checkbox' and field.get('name', '').startswith('chk_'):
            self.checkboxes[field.get('title')] = field['name']
        if tag == 'td' and 'textArea' in field.get('class', ''):
            self.in_area = True
        if tag == 'li' and self.in_area:
            self.in_item = True
            self.items.append('')

    def handle_endtag(self, tag):
        if tag == 'li':
            self.in_item = False
        if tag == 'td':
            self.in_area = False

    def handle_data(self, data):
        if self.in_item:
            self.items[-1] += data


def parse(html):
    page = Page()
    page.feed(html)
    return page


def quote(value):
    return "'" + value.replace('\\', '\\\\').replace("'", "''") + "'"


with installation() as (sql, origin, password, cli):
    root = Path(cli('-r', 'print getcwd();'))
    plugin = Path(__file__).resolve().parents[2]
    shutil.copytree(plugin, root / 'plugins/mikrotik', ignore=shutil.ignore_patterns('.git', 'vendor', 'node_modules'))
    cli('cli/plugin_manage.php', '--plugin=mikrotik', '--install', '--enable', '--allperms')
    names = TARGETS + KEEP
    sql('INSERT INTO plugin_mikrotik_users (host_id,`index`,name) VALUES ' +
        ','.join(f"(1,'{i}',{quote(name)})" for i, name in enumerate(names)))
    # The delete action also removes each user's graphs and data sources,
    # found by the users data query and the user name as the index.
    sql(f"INSERT INTO snmp_query (hash,name) VALUES ('{USERS_QUERY_HASH}','MikroTik Users')")
    query_id = sql(f"SELECT id FROM snmp_query WHERE hash='{USERS_QUERY_HASH}'")
    for table in ('graph_local', 'data_local'):
        sql(f'INSERT INTO {table} (host_id,snmp_query_id,snmp_index) VALUES ' +
            ','.join(f'(1,{query_id},{quote(name)})' for name in names))
    browser = Browser(origin)
    browser.login('admin', password)
    path = '/plugins/mikrotik/mikrotik_users.php'

    listing = parse(browser.request(path))
    # The title is the raw name after one HTML decode, so it was escaped once.
    assert set(listing.checkboxes) == set(names), listing.checkboxes
    selection = {listing.checkboxes[name]: 'on' for name in TARGETS}
    confirm = parse(browser.request(path, {'action': 'actions', 'drp_action': '1',
                                           '__csrf_magic': listing.fields['__csrf_magic'], **selection}))
    assert sorted(confirm.items) == sorted(TARGETS), confirm.items
    assert confirm.fields['selected_items'], 'Confirmation lost the selection'
    assert sql('SELECT COUNT(*) FROM plugin_mikrotik_users') == str(len(names))
    browser.request(path, confirm.fields)

    for table in ('plugin_mikrotik_users', 'graph_local', 'data_local'):
        column = 'name' if table == 'plugin_mikrotik_users' else 'snmp_index'
        assert sql(f'SELECT {column} FROM {table} ORDER BY {column}').splitlines() == sorted(KEEP), table
