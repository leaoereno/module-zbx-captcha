#!/usr/bin/env python3
"""Aplica ou remove o patch do captcha em index.php. Idempotente.
Uso: patch-index.py [--apply|--remove|--check] [--path /usr/share/zabbix/index.php]

Tres edicoes, cada uma corrigindo uma das restricoes do core descritas na
especificacao (module-zbx-captcha):

1. carrega Gate.php via require_once (restricao: nenhum modulo carrega
   para visitante anonimo na tela de login).
2. declara os dois campos de token em $fields, para que check_fields()
   NAO os apague de $_GET/$_POST/$_REQUEST (restricao: unset_not_in_list()).
3. encadeia ZbxCaptchaGate::pass() na condicao de login, sem remover
   'enter' da request (restricao: o erro so chega a view se 'enter'
   sobreviver).
"""
import argparse, datetime, shutil, sys

MARK = 'ZbxCaptchaGate'
REQUIRE_ANCHOR = "require_once dirname(__FILE__).'/include/forms.inc.php';"
REQUIRE_LINE = "require_once dirname(__FILE__).'/modules/module-zbx-captcha/Gate.php';"
FIELDS_ANCHOR = "\t'form' =>\t\t[T_ZBX_STR, O_OPT,\tnull,\t\t\tnull,\t\tnull]\n];"
FIELDS_NEW = ("\t'form' =>\t\t[T_ZBX_STR, O_OPT,\tnull,\t\t\tnull,\t\tnull],\n"
              "\t'cf-turnstile-response' => [T_ZBX_STR, O_OPT,\tP_NO_TRIM,\tnull,\tnull],\n"
              "\t'g-recaptcha-response' =>  [T_ZBX_STR, O_OPT,\tP_NO_TRIM,\tnull,\tnull]\n];")
LOGIN_ANCHOR = "if (hasRequest('enter') && CWebUser::login("
LOGIN_NEW = "if (hasRequest('enter') && ZbxCaptchaGate::pass() && CWebUser::login("


def read(path):
    with open(path, encoding='utf-8') as fh:
        return fh.read()


def write(path, text):
    stamp = datetime.datetime.now().strftime('%Y%m%d%H%M%S')
    shutil.copy2(path, f'{path}.bak-captcha-{stamp}')
    with open(path, 'w', encoding='utf-8') as fh:
        fh.write(text)


def apply(path):
    text = read(path)
    if MARK in text:
        print('OK: patch ja aplicado, nada a fazer')
        return 0
    for anchor in (REQUIRE_ANCHOR, FIELDS_ANCHOR, LOGIN_ANCHOR):
        if text.count(anchor) != 1:
            print(f'ERRO: ancora nao encontrada exatamente uma vez: {anchor[:40]!r}')
            return 2
    text = text.replace(REQUIRE_ANCHOR, REQUIRE_ANCHOR + '\n' + REQUIRE_LINE, 1)
    text = text.replace(FIELDS_ANCHOR, FIELDS_NEW, 1)
    text = text.replace(LOGIN_ANCHOR, LOGIN_NEW, 1)
    write(path, text)
    print('OK: patch aplicado')
    return 0


def remove(path):
    text = read(path)
    if MARK not in text:
        print('OK: patch ausente, nada a fazer')
        return 0
    text = text.replace('\n' + REQUIRE_LINE, '', 1)
    text = text.replace(FIELDS_NEW, FIELDS_ANCHOR, 1)
    text = text.replace(LOGIN_NEW, LOGIN_ANCHOR, 1)
    write(path, text)
    print('OK: patch removido')
    return 0


def check(path):
    text = read(path)
    parts = {
        'require': REQUIRE_LINE in text,
        'fields': "'cf-turnstile-response'" in text,
        'condicao': LOGIN_NEW in text,
    }
    for name, present in parts.items():
        print(f'{name}: {"presente" if present else "AUSENTE"}')
    if all(parts.values()):
        return 0
    return 0 if not any(parts.values()) else 3  # 3 = patch parcial


if __name__ == '__main__':
    ap = argparse.ArgumentParser()
    ap.add_argument('--path', default='/usr/share/zabbix/index.php')
    g = ap.add_mutually_exclusive_group(required=True)
    g.add_argument('--apply', action='store_true')
    g.add_argument('--remove', action='store_true')
    g.add_argument('--check', action='store_true')
    a = ap.parse_args()
    if a.apply:
        sys.exit(apply(a.path))
    if a.remove:
        sys.exit(remove(a.path))
    sys.exit(check(a.path))
