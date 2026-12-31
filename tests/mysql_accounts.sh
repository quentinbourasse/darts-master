#!/usr/bin/env bash
# Lancer via scripts/check_mysql_accounts.py. Tous les identifiants sont fictifs.
set -euo pipefail

fail() { echo "ÉCHEC : $*" >&2; exit 1; }
cd /checks
mkdir /tmp/database
server=(mysqld --datadir=/tmp/database --log-error=/tmp/mysql.log)
"${server[@]}" --initialize-insecure || { cat /tmp/mysql.log; exit 1; }
"${server[@]}" --skip-networking --mysqlx=OFF --socket=/tmp/verify.sock \
    --pid-file=/tmp/mysql.pid --daemonize || { cat /tmp/mysql.log; exit 1; }
trap 'mysqladmin --socket=/tmp/verify.sock -uroot shutdown' EXIT
client=(mysql --socket=/tmp/verify.sock -uroot --default-character-set=utf8mb4 -NB)
"${client[@]}" -e 'SELECT VERSION(); CREATE DATABASE test_migrations;'
client+=(test_migrations --init-command="SET SESSION innodb_lock_wait_timeout=15")
sql() { "${client[@]}" -e "$1"; }
expect() {
    local actual
    actual=$(sql "$2")
    [[ "$actual" == "$1" ]] || fail "$2 : attendu [$1], obtenu [$actual]"
}
reject() {
    local msg
    if msg=$(sql "$2" 2>&1); then fail "opération acceptée malgré $1"; fi
    [[ "$msg" == *"$1"* ]] || fail "erreur attendue $1, obtenu $msg"
}

# Le premier client reste connecté. Le deuxième doit attendre un verrou InnoDB
# du premier, observé par un troisième client avant de libérer la transaction.
compete() {
    local table=$1 first=$2 second=$3 expected=$4 action=${5:-COMMIT}
    local owner pid contender waiting result writer_fd
    coproc WRITER { "${client[@]}" --unbuffered; }
    pid=$WRITER_PID
    echo "START TRANSACTION; $first; SELECT CONNECTION_ID();" >&"${WRITER[1]}"
    read -rt 10 owner <&"${WRITER[0]}" || fail "transaction initiale sur $table"
    [[ $owner =~ ^[0-9]+$ ]] || fail "connexion inattendue : $owner"

    sql "$second" >/tmp/second.out 2>&1 &
    contender=$!
    for ((attempt=0; attempt<100; attempt++)); do
        # Seuls ces deux clients écrivent dans la base dédiée.
        waiting=$(sql "SELECT COUNT(*) FROM performance_schema.data_locks
            WHERE OBJECT_SCHEMA=DATABASE() AND OBJECT_NAME='$table' AND LOCK_STATUS='WAITING'")
        if (( waiting > 0 )); then break; fi
        if ! kill -0 "$contender" 2>/dev/null; then break; fi
        sleep 0.05
    done
    if (( waiting == 0 )); then
        sql "SELECT OBJECT_NAME, INDEX_NAME, LOCK_MODE, LOCK_STATUS, LOCK_DATA
             FROM performance_schema.data_locks WHERE OBJECT_SCHEMA=DATABASE()"
        fail "aucune attente sur $table : $(cat /tmp/second.out)"
    fi
    writer_fd=${WRITER[1]}
    echo "$action;" >&"$writer_fd"
    exec {writer_fd}>&-
    wait "$pid"
    if wait "$contender"; then
        result=$(cat /tmp/second.out)
    else
        result=$(cat /tmp/second.out)
        [[ "$expected" == uq_* || "$expected" == PRIMARY ]] || fail "échec inattendu : $result"
        [[ "$result" == *"ERROR 1062"* && "$result" == *"$expected"* ]] || fail "$result"
        result=$expected
    fi
    [[ "$result" == "$expected" ]] || fail "$table : attendu $expected, obtenu $result"
    echo "Concurrence OK : $table ($action, $expected)"
}

migration=0002_create_accounts_and_invitations.sql
"${client[@]}" <0001_create_schema_migrations.sql
"${client[@]}" <"$migration"
versions=$(sql "SELECT version,applied_at FROM schema_migrations ORDER BY version")
expect "0001,0002" "SELECT GROUP_CONCAT(version ORDER BY version) FROM schema_migrations"
expect 8 "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND engine='InnoDB'"
for table in accounts account_profiles invitation_requests invitations account_sessions password_reset_tokens guest_trials; do
    expect 0 "SELECT COUNT(*) FROM $table"
done
echo "Installation OK"

# Simulation SQL du contrat d'inscription. Le lien verrouillé fournit l'adresse
# et le rôle. Une erreur de profil coupe le client et annule toute la transaction.
signup() {
    echo "SET @inv=NULL;
        SELECT id INTO @inv FROM invitations
            WHERE token_hash=REPEAT('$1',32) AND used_at IS NULL AND revoked_at IS NULL
            AND sent_at IS NOT NULL AND expires_at>UTC_TIMESTAMP(6) FOR UPDATE;
        INSERT INTO accounts(email,password_hash,role,email_verified_at)
            SELECT email,'test-only',IF(kind='bootstrap_admin','admin','player'),UTC_TIMESTAMP(6)
            FROM invitations WHERE id=@inv;
        SET @account=LAST_INSERT_ID();
        INSERT INTO account_profiles(account_id,nickname)
            SELECT @account,'$2' WHERE @inv IS NOT NULL;
        UPDATE invitations SET used_at=UTC_TIMESTAMP(6),accepted_by=@account WHERE id=@inv"
}
redeem() {
    echo "START TRANSACTION; $(signup "$1" "$2"); SELECT ROW_COUNT(); COMMIT"
}
sql "INSERT INTO invitations(email,kind,token_hash,sent_at)
     VALUES ('admin@example.org','bootstrap_admin',REPEAT('a',32),UTC_TIMESTAMP(6))"
expect 1 "$(redeem a Quentin)"
expect 0 "$(redeem a Replay)"
admin=$(sql "SELECT id FROM accounts WHERE role='admin'")
expect 1 "SELECT COUNT(*) FROM accounts WHERE role='admin'"
reject uq_invitations_bootstrap "INSERT INTO invitations(email,kind,token_hash)
    VALUES ('other@example.org','bootstrap_admin',REPEAT('b',32))"
reject ck_invitations_origin "INSERT INTO invitations(email,token_hash) VALUES ('x@example.org',REPEAT('b',32))"
echo "Invitation initiale et rejeu OK"

sql "INSERT INTO invitation_requests(email) VALUES ('alice@example.org')"
reject uq_requests_pending "INSERT INTO invitation_requests(email) VALUES ('Alice@example.org')"
reject ck_requests_review "UPDATE invitation_requests SET status='accepted'"
sql "UPDATE invitation_requests SET status='rejected',reviewed_at=UTC_TIMESTAMP(6),reviewed_by=$admin;
     INSERT INTO invitation_requests(email) VALUES ('alice@example.org')"
request=$(sql "SELECT id FROM invitation_requests WHERE status='pending'")
approve="UPDATE invitation_requests SET status='accepted',reviewed_by=$admin,reviewed_at=UTC_TIMESTAMP(6)
         WHERE id=$request AND status='pending'"
compete invitation_requests "$approve" "$approve; SELECT ROW_COUNT()" 0
reject fk_invitations_request "INSERT INTO invitations(email,request_id,invited_by,token_hash)
    VALUES ('other@example.org',$request,$admin,REPEAT('b',32))"
sql "INSERT INTO invitations(email,request_id,invited_by,token_hash)
     VALUES ('ALICE@example.org',$request,$admin,REPEAT('b',32))"
expect 0 "$(redeem b Unsent)"
reject uq_invitations_open "INSERT INTO invitations(email,invited_by,token_hash)
    VALUES ('Alice@example.org',$admin,REPEAT('c',32))"
sql "UPDATE invitations SET token_hash=REPEAT('c',32),sent_at=UTC_TIMESTAMP(6) WHERE request_id=$request"
expect 0 "$(redeem b OldLink)"
expect 604800 "SELECT TIMESTAMPDIFF(SECOND,sent_at,expires_at) FROM invitations WHERE request_id=$request"
reject uq_profiles_nickname "$(redeem c QUENTIN)"
expect 0 "SELECT COUNT(*) FROM accounts WHERE email_key='alice@example.org'"
expect 1 "SELECT COUNT(*) FROM invitations WHERE request_id=$request AND used_at IS NULL"
compete invitations "$(signup c Alice)" "$(redeem c SecondName)" 0
alice=$(sql "SELECT id FROM accounts WHERE email_key='alice@example.org'")
expect 1 "SELECT COUNT(*) FROM accounts a JOIN account_profiles p ON a.id=p.account_id
    JOIN invitations i ON i.accepted_by=a.id WHERE a.id=$alice AND a.role='player'
    AND p.visibility='private' AND p.nickname='Alice' AND i.used_at IS NOT NULL"
reject ck_invitations_use "UPDATE invitations SET used_at=expires_at WHERE request_id=$request"
reject ck_invitations_use "UPDATE invitations SET revoked_at=UTC_TIMESTAMP(6) WHERE request_id=$request"
reject ck_profiles_nickname "UPDATE account_profiles SET nickname='ab' WHERE account_id=$alice"
reject uq_profiles_nickname "UPDATE account_profiles SET nickname='quentin' WHERE account_id=$alice"
reject ck_profiles_country "UPDATE account_profiles SET country_code='fr' WHERE account_id=$alice"
sql "UPDATE account_profiles SET country_code='FR',avatar_key='photo.webp' WHERE account_id=$alice"
echo "Demande, renvoi, inscription, annulation et profil OK"

sql "INSERT INTO invitations(email,invited_by,token_hash,created_at,sent_at) VALUES
    ('expired@example.org',$admin,REPEAT('d',32),UTC_TIMESTAMP()-INTERVAL 8 DAY,UTC_TIMESTAMP()-INTERVAL 8 DAY),
    ('bob@example.org',$admin,REPEAT('e',32),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
    ('carol@example.org',$admin,REPEAT('f',32),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))"
expect 0 "$(redeem d Expired)"
reject uq_invitations_token "INSERT INTO invitations(email,invited_by,token_hash)
    VALUES ('other@example.org',$admin,REPEAT('e',32))"
reject uq_invitations_open "INSERT INTO invitations(email,invited_by,token_hash)
    VALUES ('expired@example.org',$admin,REPEAT('h',32))"
sql "UPDATE invitations SET revoked_at=UTC_TIMESTAMP(6) WHERE token_hash=REPEAT('d',32);
    INSERT INTO invitations(email,invited_by,token_hash)
    VALUES ('expired@example.org',$admin,REPEAT('h',32))"
compete account_profiles "$(signup e DartsPro)" "$(redeem f DARTSPRO)" uq_profiles_nickname
expect 0 "SELECT COUNT(*) FROM accounts WHERE email_key='carol@example.org'"
expect 1 "$(redeem f Carol)"
create_account="INSERT INTO accounts(email,password_hash,email_verified_at)"
compete accounts "$create_account VALUES ('double@example.org','test',UTC_TIMESTAMP(6))" \
    "$create_account VALUES ('DOUBLE@example.org','test',UTC_TIMESTAMP(6))" uq_accounts_email
expect 1 "SELECT COUNT(*) FROM accounts WHERE email_key='double@example.org'"
reject fk_invitations_recipient "UPDATE invitations SET used_at=UTC_TIMESTAMP(6),
    accepted_by=(SELECT id FROM accounts WHERE email_key='double@example.org')
    WHERE token_hash=REPEAT('e',32)"
expect 1 "SELECT COUNT(*) FROM accounts a JOIN invitations i ON i.accepted_by=a.id
    WHERE a.email_key='bob@example.org' AND i.token_hash=REPEAT('e',32)"
sql "INSERT INTO invitations(email,invited_by,token_hash,sent_at)
    VALUES ('eve@example.org',$admin,REPEAT('g',32),UTC_TIMESTAMP(6))"
compete invitations "UPDATE invitations SET revoked_at=UTC_TIMESTAMP(6) WHERE token_hash=REPEAT('g',32)" \
    "$(redeem g Revoked)" 0
expect 0 "SELECT COUNT(*) FROM accounts WHERE email IN ('eve@example.org','expired@example.org')"

sql "INSERT INTO account_sessions(account_id,token_hash,expires_at) VALUES
    ($alice,REPEAT('x',32),UTC_TIMESTAMP()+INTERVAL 1 DAY),
    ($alice,REPEAT('y',32),UTC_TIMESTAMP()+INTERVAL 1 DAY),
    ($admin,REPEAT('a',32),UTC_TIMESTAMP()+INTERVAL 1 DAY)"
reject ck_sessions_token "INSERT INTO account_sessions(account_id,token_hash,expires_at)
    VALUES ($admin,'short',UTC_TIMESTAMP()+INTERVAL 1 DAY)"
reject uq_sessions_token "INSERT INTO account_sessions(account_id,token_hash,expires_at)
    VALUES ($admin,REPEAT('x',32),UTC_TIMESTAMP()+INTERVAL 1 DAY)"
reject ck_sessions_dates "INSERT INTO account_sessions(account_id,token_hash,expires_at)
    VALUES ($admin,REPEAT('s',32),UTC_TIMESTAMP()-INTERVAL 1 DAY)"
reject fk_sessions_account "INSERT INTO account_sessions(account_id,token_hash,expires_at)
    VALUES (999999,REPEAT('u',32),UTC_TIMESTAMP()+INTERVAL 1 DAY)"
sql "UPDATE account_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE account_id=$alice AND token_hash=REPEAT('x',32)"
active="SELECT COUNT(*) FROM account_sessions WHERE revoked_at IS NULL AND expires_at>UTC_TIMESTAMP(6)"
expect 1 "$active AND account_id=$alice"
sql "INSERT INTO account_sessions(account_id,token_hash,expires_at)
    VALUES ($alice,REPEAT('r',32),UTC_TIMESTAMP()+INTERVAL 1 DAY)"
expect 2 "$active AND account_id=$alice"
reset="INSERT INTO password_reset_tokens(account_id,token_hash,expires_at)"
sql "$reset VALUES ($alice,REPEAT('z',32),UTC_TIMESTAMP()+INTERVAL 30 MINUTE)"
reject uq_reset_open "$reset VALUES ($alice,REPEAT('w',32),UTC_TIMESTAMP()+INTERVAL 30 MINUTE)"
sql "UPDATE password_reset_tokens SET revoked_at=UTC_TIMESTAMP(6) WHERE account_id=$alice;
    $reset VALUES ($alice,REPEAT('w',32),UTC_TIMESTAMP()+INTERVAL 30 MINUTE)"
reject ck_reset_dates "UPDATE password_reset_tokens SET used_at=expires_at WHERE token_hash=REPEAT('w',32)"
consume="UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP(6)
    WHERE token_hash=REPEAT('w',32) AND used_at IS NULL AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP(6)"
compete password_reset_tokens "$consume;
    UPDATE accounts SET password_hash='changed' WHERE id=$alice;
    UPDATE account_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE account_id=$alice AND revoked_at IS NULL" \
    "$consume; SELECT ROW_COUNT()" 0
expect 0 "$active AND account_id=$alice"
expect 1 "$active AND account_id=$admin"
expect changed "SELECT password_hash FROM accounts WHERE id=$alice"
expect 1 "SELECT COUNT(*) FROM password_reset_tokens WHERE used_at IS NOT NULL AND revoked_at IS NULL"
reject fk_invitations_recipient "DELETE FROM accounts WHERE id=$alice"
sql "START TRANSACTION; DELETE FROM invitations WHERE accepted_by=$alice;
    DELETE FROM invitation_requests WHERE email_key='alice@example.org';
    DELETE FROM accounts WHERE id=$alice; COMMIT"
for table in account_profiles account_sessions password_reset_tokens; do
    expect 0 "SELECT COUNT(*) FROM $table WHERE account_id=$alice"
done
expect 1 "$active AND account_id=$admin"
expect 0 "SELECT COUNT(*) FROM accounts WHERE id=$alice"
expect 0 "SELECT COUNT(*) FROM invitations WHERE email_key='alice@example.org'"
expect 0 "SELECT COUNT(*) FROM invitation_requests WHERE email_key='alice@example.org'"
echo "Sessions, récupération et suppression ciblée OK"

demo="INSERT INTO guest_trials(browser_token_hash,game_id)"
compete guest_trials "$demo VALUES (REPEAT('a',32),REPEAT('0',32))" \
    "$demo VALUES (REPEAT('a',32),REPEAT('1',32))" PRIMARY
expect "00000000000000000000000000000000" "SELECT game_id FROM guest_trials
    WHERE browser_token_hash=REPEAT('a',32) AND finished_at IS NULL"
sql "UPDATE guest_trials SET finished_at=UTC_TIMESTAMP(6)"
expect 0 "SELECT COUNT(*) FROM guest_trials WHERE browser_token_hash=REPEAT('a',32) AND finished_at IS NULL"
reject ck_trials_game "$demo VALUES (REPEAT('b',32),'invalid')"
reject PRIMARY "$demo VALUES (REPEAT('a',32),REPEAT('1',32))"
reject uq_trials_game "$demo VALUES (REPEAT('b',32),REPEAT('0',32))"
compete guest_trials "$demo VALUES (REPEAT('b',32),REPEAT('2',32))" \
    "$demo VALUES (REPEAT('b',32),REPEAT('3',32)); SELECT ROW_COUNT()" 1 ROLLBACK
expect 1 "SELECT COUNT(*) FROM guest_trials WHERE game_id=REPEAT('3',32)"
echo "Démo unique, reprise et abandon de transaction OK"

before=$(sql "SELECT * FROM accounts ORDER BY id")
"${client[@]}" <"$migration"
expect "$versions" "SELECT version,applied_at FROM schema_migrations ORDER BY version"
expect "$before" "SELECT * FROM accounts ORDER BY id"
expect 2 "SELECT COUNT(*) FROM guest_trials"
echo "Réapplication sur données existantes OK"
echo "Tests MySQL 0002 réussis."
