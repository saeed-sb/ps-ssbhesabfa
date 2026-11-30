#!/usr/bin/env python3
"""Retire one known merged branch after the new release has been published."""
import json
import os
import re
import urllib.error
import urllib.parse
import urllib.request

REPOSITORY = 'saeed-sb/ps-ssbhesabfa'
BRANCH = 'codex/qestyar-receivable-accounting'
MERGED_TIP = '326658dca29dbde70d9867d08fb44c5011600a1c'


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, response, code, message, headers, new_url):
        return None


def main():
    if os.environ.get('GITHUB_REPOSITORY') != REPOSITORY or os.environ.get('GITHUB_REF') != 'refs/heads/main':
        raise RuntimeError('Branch cleanup is restricted to the expected repository and main branch.')
    commit = os.environ.get('GITHUB_SHA', '')
    token = os.environ.get('GH_TOKEN', '')
    if not re.fullmatch(r'[0-9a-f]{40}', commit) or not token:
        raise RuntimeError('Missing exact release identity or workflow token.')
    opener = urllib.request.build_opener(NoRedirect())

    def api(method, suffix, missing=False):
        request = urllib.request.Request('https://api.github.com/repos/' + REPOSITORY + suffix,
            method=method, headers={'Authorization': 'Bearer ' + token,
                'Accept': 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28',
                'User-Agent': 'merged-installment-branch-cleanup'})
        try:
            with opener.open(request, timeout=30) as response:
                data = response.read()
                return json.loads(data.decode('utf-8')) if data else None
        except urllib.error.HTTPError as error:
            if missing and error.code == 404:
                return None
            raise RuntimeError('GitHub branch cleanup failed (HTTP %s).' % error.code) from None

    reference = '/git/ref/heads/' + urllib.parse.quote(BRANCH, safe='')
    current = api('GET', reference, missing=True)
    if current is None:
        print('The merged installment branch is already absent.')
        return
    if current.get('object', {}).get('sha') != MERGED_TIP:
        print('Preserved the branch because its head has changed.')
        return
    comparison = api('GET', '/compare/' + MERGED_TIP + '...' + commit)
    if comparison.get('status') not in ('ahead', 'identical') or comparison.get('merge_base_commit', {}).get('sha') != MERGED_TIP:
        raise RuntimeError('The branch history is not fully retained by the release commit.')
    pulls = api('GET', '/pulls?state=open&head=' + urllib.parse.quote('saeed-sb:' + BRANCH, safe=''))
    if pulls:
        print('Preserved the branch because it has an open pull request.')
        return
    if api('GET', reference).get('object', {}).get('sha') != MERGED_TIP:
        print('Preserved the branch because it changed during verification.')
        return
    api('DELETE', '/git/refs/heads/' + urllib.parse.quote(BRANCH, safe=''))
    if api('GET', reference, missing=True) is not None:
        raise RuntimeError('GitHub did not confirm deletion of the merged branch.')
    print('Removed the merged installment branch; its complete history remains on main.')


if __name__ == '__main__':
    main()
