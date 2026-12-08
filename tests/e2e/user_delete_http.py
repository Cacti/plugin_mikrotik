"""Delete one plugin user through the confirmation form in a disposable Cacti installation.

Run with PYTHONPATH set to the maintenance core checkout's tests/e2e directory.
"""
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
from html.parser import HTMLParser
from pathlib import Path
import shutil

from disposable_http import Browser, installation


class HiddenFields(HTMLParser):
    def __init__(self):
        super().__init__()
        self.fields = {}

    def handle_starttag(self, tag, attrs):
        field = dict(attrs)
        if tag == 'input' and field.get('type') == 'hidden' and 'name' in field:
            self.fields[field['name']] = field.get('value', '')


with installation() as (sql, origin, password, cli):
    root = Path(cli('-r', 'print getcwd();'))
    plugin = Path(__file__).resolve().parents[2]
    shutil.copytree(plugin, root / 'plugins/mikrotik', ignore=shutil.ignore_patterns('.git', 'vendor', 'node_modules'))
    cli('cli/plugin_manage.php', '--plugin=mikrotik', '--install', '--enable', '--allperms')
    sql("INSERT INTO plugin_mikrotik_users (host_id,`index`,name) VALUES (1,'1','LABUSER'),(1,'2','KEEPUSER')")
    browser = Browser(origin)
    browser.login('admin', password)
    path = '/plugins/mikrotik/mikrotik_users.php'
    form = HiddenFields()
    form.feed(browser.request(path))
    confirm = HiddenFields()
    confirm.feed(browser.request(path, {'action': 'actions', 'drp_action': '1', 'chk_LABUSER': 'on',
                                       '__csrf_magic': form.fields['__csrf_magic']}))
    assert 'LABUSER' in confirm.fields['selected_items']
    assert sql("SELECT COUNT(*) FROM plugin_mikrotik_users WHERE host_id=1") == '2'
    browser.request(path, confirm.fields)
    assert sql("SELECT name FROM plugin_mikrotik_users WHERE host_id=1") == 'KEEPUSER'
