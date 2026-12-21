# SPDX-FileCopyrightText: 2026-present Mauro Vallotti
# SPDX-License-Identifier: GPL-2.0-or-later
"""Reads the ZAP report of the weekly scan: fails on any alert of medium or high risk with an instance that is not a
known false positive (each one below says why, and is limited to where it was analysed). Low and informational
alerts are listed and never fail the run."""
import json
import re
import sys

# Analysed in the global attack round (area 11). (plugin id, URL pattern, extra condition, reason)
KNOWN = [
    ('10038', r'^https://[^/]+/(\?.*|[a-z0-9-]+(\?.*)?|forms/.*|media/.*)?$', None,
     'CSP of the public pages: optional, set by the owner (Sicurezza); the panel has its own'),
    ('10055', r'/admin/(forms/\d+/preview|preview/\d+/[a-z-]+)$', None,
     'previews (a form, a page): answered with CSP "sandbox" without allow-same-origin (an opaque origin of their own)'),
    ('10202', r'/admin/forms/\d+/preview$', None,
     'the previewed public form: public forms use a honeypot and limits, not a session token'),
    ('6', r'/admin/media/', lambda a, i: a.get('confidence') == '1' and not i.get('evidence'),
     'low-confidence guess (same answer with the path as value): folder names and moves are database rows, no file path'),
    ('6', r'/admin/ai-access/(grants/)?\d+/scopes$', lambda a, i: a.get('confidence') == '1' and not i.get('evidence'),
     'low-confidence guess (same answer with the path as value): the posted scopes are intersected with the fixed list of the role, never a path'),
    ('40025', r'.*', None, 'Proxy Disclosure inferred from the Server header; TRACE answers 405, no proxy in front'),
]


def known(alert, inst):
    for pid, pattern, cond, reason in KNOWN:
        if pid == str(alert.get('pluginid')) and re.search(pattern, inst.get('uri', '')) and (cond is None or cond(alert, inst)):
            return reason
    return None


report = json.load(open(sys.argv[1]))
failed = []
for site in report.get('site', []):
    for alert in site.get('alerts', []):
        insts = alert.get('instances', [])
        print(f"[{alert.get('riskdesc')}] {alert.get('pluginid')} {alert.get('name')} ({len(insts)}x)")
        for inst in insts:
            reason = known(alert, inst)
            line = f"    {inst.get('method', '')} {inst.get('uri', '')} {inst.get('param', '')}".rstrip()
            if reason:
                print(f'{line}  (noto: {reason})')
            else:
                print(line)
                if int(alert.get('riskcode', 0)) >= 2:
                    failed.append(f"{alert.get('pluginid')} {alert.get('name')}: {inst.get('method', '')} {inst.get('uri', '')}")
if failed:
    print('\nAvvisi di rischio medio o alto da esaminare:\n  ' + '\n  '.join(failed))
    sys.exit(1)
print('\nNessun avviso di rischio medio o alto nuovo.')
