#!/usr/bin/env bash
# Managed by jiannius/playbook and rewritten by boost:update. Change it in the package.
#
# A Claude Code PreToolUse hook for the Bash tool: refuses a `git push` to main or dev. It guards
# against mistakes and is not a lock.
#
# It always exits 0. It refuses by printing a "deny" decision. When it cannot tell where a push
# goes, it lets the command through and says so. Only bash and git, and bash 3.2 must run it.

export LC_ALL=C

deny() {
    printf '%s\n' '{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny","permissionDecisionReason":"Pushing to main or dev is blocked in Claude Code. Push the feature branch and open a pull request instead (`git push -u origin <branch>`, then `gh pr create`). Do not work around this. A person who really means it types the command in their own terminal."}}'
    exit 0
}

note() {
    local text='playbook could not tell where this push goes, so it did not block it. Check that it does not push to main or dev.'
    printf '{"systemMessage":"%s","hookSpecificOutput":{"hookEventName":"PreToolUse","additionalContext":"%s"}}\n' "$text" "$text"
}

# The next character of stdin, into the caller's $c.
next() { IFS= read -r -n 1 -d '' c; }

# Keeps the two strings this needs from the hook's JSON: cwd and tool_input.command.
read_json() {
    local c text= key= last= string= colon=

    while next; do
        if [ -z "$string" ]; then
            case $c in
                '"') string=1 text= ;;
                :) colon=1 key=$last ;;
                ' ' | $'\t' | $'\r' | $'\n') ;;
                *) colon= ;;
            esac
        elif [ "$c" = '"' ]; then
            if [ -n "$colon" ]; then
                case $key in
                    cwd) cwd=$text ;;
                    command) cmd=$text found=1 ;;
                esac
            fi
            last=$text string= colon=
        elif [ "$c" = '\' ]; then
            next
            case $c in
                n) text+=$'\n' ;;
                t) text+=$'\t' ;;
                r | b | f) text+=' ' ;;
                u)
                    IFS= read -r -n 4 c
                    case $c in
                        00[2-7]?) printf -v c "\\x${c#00}" ;;
                        *) c='?' ;;
                    esac
                    text+=$c
                    ;;
                *) text+=$c ;;
            esac
        else
            text+=$c
        fi
    done
}

# Reads shell text up to the character that closes this level (")" or a backtick), or to the end,
# and judges each simple command in it. Quoted text and heredoc bodies are data, not commands.
scan() {
    local closer=$1 c words word= has= quote= prev= redirect= heredocs
    words=() heredocs=()

    while next; do
        if [ -n "$quote" ]; then
            case $c in
                '"') quote= ;;
                '\')
                    next
                    [ "$c" = $'\n' ] || word+=$c
                    c=
                    ;;
                '(') if [ "$prev" = '$' ]; then inner ')'; else word+=$c; fi ;;
                *) word+=$c ;;
            esac
        else
            case $c in
                ' ' | $'\t') end_word ;;
                $'\n') end_line ;;
                ';' | '&' | '|')
                    # The "&" of 2>&1 and the "|" of >| belong to the redirection.
                    if [ -z "$redirect" ] || [ -n "$has" ] || [ "$c" = ';' ]; then end_command; fi
                    ;;
                '<' | '>')
                    # The "2" of 2>x is not an argument.
                    case $word in *[!0-9]*) ;; *) word= has= ;; esac
                    end_word
                    redirect+=$c
                    ;;
                '(') inner ')' ;;
                ')')
                    end_command
                    [ "$closer" = ')' ] && return
                    ;;
                '`')
                    if [ "$closer" = '`' ]; then
                        end_command
                        return
                    fi
                    word+=$c has=1
                    inner '`'
                    ;;
                '{' | '}') if [ -n "$has" ]; then word+=$c; else end_command; fi ;;
                '#')
                    if [ -n "$has" ]; then
                        word+=$c
                    else
                        IFS= read -r c
                        end_line
                    fi
                    ;;
                "'")
                    IFS= read -r -d "'" c
                    word+=$c has=1
                    ;;
                '"') quote=1 has=1 ;;
                '\')
                    next
                    [ "$c" = $'\n' ] || word+=$c has=1
                    c=
                    ;;
                *) word+=$c has=1 ;;
            esac
        fi
        prev=$c
    done

    end_command
}

# A subshell or a substitution: its commands run too, and its `cd` stays inside it.
inner() {
    # bash crashes when it recurses without end.
    [ ${#FUNCNAME[@]} -lt 200 ] || return 0

    local outside=$dir
    scan "$1"
    dir=$outside
    [ -n "$has" ] || redirect=
}

# The word in hand is an argument, a redirection's target or a heredoc's delimiter.
end_word() {
    [ -n "$has" ] || return 0

    case $redirect in
        '') words+=("$word") ;;
        '<<')
            # "<<- EOF": the delimiter is still to come.
            if [ "$word" = - ]; then
                word= has=
                return
            fi
            heredocs+=("${word#-}")
            ;;
    esac

    word= has= redirect=
}

end_command() {
    end_word
    [ ${#words[@]} -eq 0 ] || judge "${words[@]}"
    words=() redirect=
}

# A newline ends the command. The bodies of the heredocs opened on that line follow it.
end_line() {
    local delimiter body
    end_command

    for delimiter in "${heredocs[@]}"; do
        while IFS= read -r body; do
            while [ "${body:0:1}" = $'\t' ]; do body=${body:1}; done
            [ "$body" = "$delimiter" ] && break
        done
    done

    heredocs=()
}

# Sets $REPLY to the directory $2 as seen from $1, or to nothing when that cannot be known.
resolve() {
    case $2 in
        - | *'$'* | *'`'*) REPLY= ;;
        /*) REPLY=$2 ;;
        '~' | '~/'*) REPLY=$HOME${2#\~} ;;
        *) REPLY=${1:+$1/$2} ;;
    esac
}

# One simple command: follow a `cd`, remember a branch switch, judge a push.
judge() {
    local at=$dir gitdir=

    while :; do
        case $1 in
            [A-Za-z_]*=* | sudo | command | env | time | nohup | exec | '!' | if | then | elif | else | do | while | until) shift ;;
            *) break ;;
        esac
    done

    case $1 in
        cd)
            while [[ $2 == -?* ]]; do shift; done
            resolve "$dir" "${2:-$HOME}"
            dir=$REPLY
            return
            ;;
        pushd | popd)
            dir=
            return
            ;;
        git | */git) shift ;;
        *) return ;;
    esac

    # git's own options, before the subcommand.
    while :; do
        case $1 in
            -C)
                resolve "$at" "$2"
                at=$REPLY
                shift
                shift
                ;;
            --git-dir=*)
                gitdir=${1#*=}
                shift
                ;;
            --git-dir)
                gitdir=$2
                shift
                shift
                ;;
            -c | --work-tree | --namespace)
                shift
                shift
                ;;
            -*) shift ;;
            *) break ;;
        esac
    done

    case $1 in
        push)
            shift
            judge_push "$@"
            ;;
        checkout | switch)
            # With "--" it restores files. Without it, the branch may be another one by the push.
            case " $* " in *' -- '*) ;; *) switched=1 ;; esac
            ;;
    esac
}

judge_push() {
    local remote= seen= tags= refs ref destination
    refs=()

    while [ $# -gt 0 ]; do
        case $1 in
            --all | --branches | --mirror) deny ;;
            --tags) tags=1 ;;
            -o | --push-option | --repo | --receive-pack | --exec) shift ;;
            -*) ;;
            *) if [ -n "$seen" ]; then refs+=("$1"); else remote=$1 seen=1; fi ;;
        esac
        shift
    done

    case $remote in
        *'$'* | *'`'*)
            unsure=1
            [ ${#refs[@]} -eq 0 ] && return
            ;;
    esac

    if [ ${#refs[@]} -eq 0 ]; then
        [ -n "$tags" ] || judge_current bare
        return
    fi

    set -- "${refs[@]}"

    while [ $# -gt 0 ]; do
        ref=${1#+}
        shift

        case $ref in
            tag) shift ;;
            :) deny ;;
            HEAD | @) judge_current ;;
            *)
                destination=${ref##*:}
                destination=${destination#refs/heads/}
                destination=${destination#heads/}

                case $destination in
                    main | dev | '*' | 'refs/*') deny ;;
                    *'$'* | *'`'*) unsure=1 ;;
                esac
                ;;
        esac
    done
}

# A push of the current branch: HEAD, or a bare push, which may also go to the branch's upstream.
judge_current() {
    local branch

    if [ -n "$switched" ] || [ -z "$at" ]; then
        unsure=1
        return
    fi

    branch=$(git -C "$at" ${gitdir:+--git-dir="$gitdir"} symbolic-ref -q HEAD 2>/dev/null)

    case $? in
        0) branch=${branch#refs/heads/} ;;
        1) return ;; # detached HEAD
        *)
            unsure=1
            return
            ;;
    esac

    case $branch in main | dev) deny ;; esac

    if [ "$1" = bare ]; then
        case $(git -C "$at" ${gitdir:+--git-dir="$gitdir"} config "branch.$branch.merge") in
            refs/heads/main | refs/heads/dev) deny ;;
        esac
    fi
}

IFS= read -r -d '' input
case $input in *push*) ;; *) exit 0 ;; esac

cwd= cmd= found=
read_json <<<"$input"

if [ -z "$found" ]; then
    note
    exit 0
fi

case $cmd in *push*) ;; *) exit 0 ;; esac

dir=$cwd switched= unsure=
scan '' <<<"$cmd"

[ -n "$unsure" ] && note
exit 0
