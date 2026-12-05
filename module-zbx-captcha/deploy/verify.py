#!/usr/bin/env python3
"""Confere a integridade do deploy do module-zbx-captcha.
Uso: verify.py [--root /usr/share/zabbix] [--quiet] [--record-native-hash]

Checagens, nesta ordem (ver tabela da especificacao):
  1. Gate.php existe e e legivel
  2. as tres partes do patch estao presentes em index.php
  3. local/app/views/general.login.php existe
  4. hash de include/views/general.login.php bate com o registrado
  5. arquivo de secret com modo 0640 e dono correto
  6. php -l limpo nos arquivos tocados

Codigos de saida (prioridade do maior para o menor quando ha mais de uma
falha): 6 sintaxe PHP quebrada, 5 permissao de arquivo incorreta,
4 view divergente, 3 patch parcial, 1 arquivo de deploy faltando, 0 tudo certo.
"""
import argparse
import hashlib
import importlib.util
import os
import pwd
import grp
import stat
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
MODULE_DIR = os.path.dirname(HERE)
SECRET_FILE = '/etc/zabbix/web/captcha-secret.php'
NATIVE_HASH_FILE = os.path.join(HERE, 'native-login.sha256')
WEB_USER = os.environ.get('WEB_USER', 'apache')


def log(quiet, msg):
    if not quiet:
        print(msg)


def load_patch_module():
    spec = importlib.util.spec_from_file_location('patch_index', os.path.join(HERE, 'patch-index.py'))
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def sha256_of(path):
    h = hashlib.sha256()
    with open(path, 'rb') as fh:
        h.update(fh.read())
    return h.hexdigest()


def check_gate(root, quiet):
    path = os.path.join(root, 'modules', 'module-zbx-captcha', 'Gate.php')
    ok = os.path.isfile(path) and os.access(path, os.R_OK)
    log(quiet, f"Gate.php: {'presente e legivel' if ok else 'AUSENTE ou sem permissao de leitura'} ({path})")
    return ok


def check_patch(root, quiet):
    index_php = os.path.join(root, 'index.php')
    if not os.path.isfile(index_php):
        log(quiet, f"patch index.php: AUSENTE arquivo {index_php}")
        return 1  # deploy incompleto, nao e nem sucesso nem "parcial"
    patch = load_patch_module()
    code = patch.check(index_php)
    log(quiet, f"patch index.php: {'completo' if code == 0 else 'PARCIAL' if code == 3 else 'ausente'}")
    return code


def check_local_view(root, quiet):
    path = os.path.join(root, 'local', 'app', 'views', 'general.login.php')
    ok = os.path.isfile(path)
    log(quiet, f"view override: {'presente' if ok else 'AUSENTE'} ({path})")
    return ok


def check_native_hash(root, quiet, record):
    native = os.path.join(root, 'include', 'views', 'general.login.php')
    if not os.path.isfile(native):
        log(quiet, f"view nativa: AUSENTE ({native})")
        return None
    current = sha256_of(native)

    if record:
        with open(NATIVE_HASH_FILE, 'w', encoding='utf-8') as fh:
            fh.write(current + '\n')
        log(quiet, f"view nativa: hash registrado ({current})")
        return True

    if not os.path.isfile(NATIVE_HASH_FILE):
        log(quiet, f"view nativa: SEM HASH REGISTRADO em {NATIVE_HASH_FILE} — execute --record-native-hash no deploy inicial")
        return None

    with open(NATIVE_HASH_FILE, encoding='utf-8') as fh:
        expected = fh.read().strip()

    ok = (current == expected)
    log(quiet, f"view nativa: {'hash confere' if ok else 'HASH DIVERGENTE — Zabbix alterou a view, revisar o diff'}")
    return ok


def check_secret_perms(quiet):
    if not os.path.isfile(SECRET_FILE):
        log(quiet, f"secret: AUSENTE ({SECRET_FILE}) — captcha nao pode estar ativo")
        return None

    st = os.stat(SECRET_FILE)
    mode_ok = stat.S_IMODE(st.st_mode) == 0o640

    try:
        owner = pwd.getpwuid(st.st_uid).pw_name
    except KeyError:
        owner = str(st.st_uid)
    try:
        group = grp.getgrgid(st.st_gid).gr_name
    except KeyError:
        group = str(st.st_gid)

    owner_ok = (owner == 'root')
    group_ok = (group == WEB_USER)

    ok = mode_ok and owner_ok and group_ok
    log(quiet, f"secret: modo={oct(stat.S_IMODE(st.st_mode))} dono={owner}:{group} "
               f"{'OK' if ok else 'INCORRETO — esperado 0640 root:' + WEB_USER}")
    return ok


def check_php_syntax(root, quiet):
    targets = []
    for base, _dirs, files in os.walk(MODULE_DIR):
        for f in files:
            if f.endswith('.php'):
                targets.append(os.path.join(base, f))

    local_view = os.path.join(root, 'local', 'app', 'views', 'general.login.php')
    if os.path.isfile(local_view):
        targets.append(local_view)

    index_php = os.path.join(root, 'index.php')
    if os.path.isfile(index_php):
        targets.append(index_php)

    all_ok = True
    for path in targets:
        try:
            result = subprocess.run(['php', '-l', path], capture_output=True, text=True, timeout=30)
        except FileNotFoundError:
            log(quiet, "php -l: binario 'php' nao encontrado no PATH, pulando checagem de sintaxe")
            return None
        if result.returncode != 0:
            all_ok = False
            log(quiet, f"php -l: ERRO em {path}\n{result.stdout}{result.stderr}")

    log(quiet, f"php -l: {'limpo em todos os arquivos tocados' if all_ok else 'FALHOU'}")
    return all_ok


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--root', default='/usr/share/zabbix')
    ap.add_argument('--quiet', action='store_true')
    ap.add_argument('--record-native-hash', action='store_true')
    args = ap.parse_args()

    gate_ok = check_gate(args.root, args.quiet)
    patch_code = check_patch(args.root, args.quiet)
    view_ok = check_local_view(args.root, args.quiet)
    hash_ok = check_native_hash(args.root, args.quiet, args.record_native_hash)
    secret_ok = check_secret_perms(args.quiet)
    syntax_ok = check_php_syntax(args.root, args.quiet)

    if syntax_ok is False:
        code = 6
    elif secret_ok is False:
        code = 5
    elif hash_ok is False:
        code = 4
    elif patch_code == 3:
        code = 3
    elif not gate_ok or not view_ok or patch_code == 1:
        code = 1
    else:
        code = 0

    log(args.quiet, f"resultado: {code}")
    return code


if __name__ == '__main__':
    sys.exit(main())
