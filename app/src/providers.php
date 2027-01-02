<?php
declare(strict_types=1);

require_once __DIR__.'/knowledge-search.php';
require_once __DIR__.'/knowledge-engine.php';

function provider_catalog(): array {
    return [
        'nvidia'=>[
            'label'=>'NVIDIA',
            'base'=>'https://integrate.api.nvidia.com/v1/chat/completions',
            'model'=>'nvidia/nemotron-3.5-lightning-30b-a3b',
            'key_file'=>'/run/atesou-keys/nvidia'
        ],
        'gemini'=>[
            'label'=>'Gemini',
            'base'=>'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent',
            'model'=>'gemini-3.8-flash',
            'key_file'=>'/run/atesou-keys/gemini',
            'type'=>'gemini'
        ],
        'vaaya'=>[
            'label'=>'Vaaya',
            'base'=>'https://vaaya.ai/api/llm/v1/chat/completions',
            'model'=>'vaaya/free',
            'key_file'=>'/run/atesou-keys/vaaya'
        ],
        'groq'=>[
            'label'=>'Groq',
            'base'=>'https://api.groq.com/openai/v1/chat/completions',
            'model'=>'openai/gpt-oss-120b',
            'key_file'=>'/run/atesou-keys/groq'
        ]
    ];
}

function provider_order(string $preferred = ''): array {
    $order = ['nvidia','gemini','vaaya','groq'];
    if (in_array($preferred, $order, true)) {
        $order = array_values(array_unique(array_merge([$preferred], $order)));
    }
    return $order;
}

/**
 * Niveau maximal de données qu'un fournisseur peut recevoir
 * (0 public, 1 interne, 2 sensible). Réglable : COMM_CLEARANCE_GROQ=0
 */
function provider_clearance(string $id): int {
    $default = $id === 'vaaya' ? '0' : '1';
    $v = envv('COMM_CLEARANCE_'.strtoupper($id), $default);
    return in_array($v, ['0','1','2'], true) ? (int)$v : 0;
}

function max_output_tokens(): int {
    return max(500, min(32000, (int)envv('COMM_MAX_TOKENS', '4000')));
}

function provider_key(array $p): string {
    $path = $p['key_file'];
    return is_readable($path)
        ? trim((string)file_get_contents($path))
        : '';
}

function provider_status(): array {
    $out = [];
    foreach (provider_catalog() as $id=>$p) {
        $out[$id] = [
            'label'=>$p['label'],
            'configured'=>provider_key($p) !== '',
            'model'=>$p['model']
        ];
    }
    return $out;
}

function http_post_json(string $url, array $headers, array $payload, int $timeout=60): array {
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        throw new RuntimeException('Impossible de préparer la requête JSON.');
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST=>true,
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_POSTFIELDS=>$json,
        CURLOPT_CONNECTTIMEOUT=>min(8, $timeout),
        CURLOPT_TIMEOUT=>$timeout
    ]);

    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        throw new RuntimeException('Erreur réseau : '.mb_substr($err,0,180));
    }

    $data = json_decode($raw,true);

    if ($status < 200 || $status >= 300) {
        $msg = is_array($data)
            ? ($data['error']['message'] ?? $data['message'] ?? 'Réponse API en erreur')
            : 'Réponse API invalide';

        throw new RuntimeException('HTTP '.$status.' : '.mb_substr((string)$msg,0,220));
    }

    if (!is_array($data)) {
        throw new RuntimeException('Réponse JSON invalide.');
    }

    return $data;
}

function parse_openai_response(array $data): array {
    $text = $data['choices'][0]['message']['content'] ?? null;
    if (is_array($text)) {
        $text = implode("\n",array_map(fn($x)=>is_array($x) ? ($x['text'] ?? '') : '', $text));
    }
    if (!is_string($text) || trim($text)==='') {
        throw new RuntimeException('Aucun texte retourné.');
    }
    return [
        'text'=>trim($text),
        'truncated'=>($data['choices'][0]['finish_reason'] ?? '') === 'length',
        'in'=>$data['usage']['prompt_tokens'] ?? null,
        'out'=>$data['usage']['completion_tokens'] ?? null
    ];
}

function parse_gemini_response(array $data): array {
    $text = '';
    foreach (($data['candidates'][0]['content']['parts'] ?? []) as $part) {
        if (empty($part['thought'])) $text .= $part['text'] ?? '';
    }
    if (trim($text)==='') {
        throw new RuntimeException('Gemini n’a retourné aucun texte.');
    }
    $u = $data['usageMetadata'] ?? [];
    return [
        'text'=>trim($text),
        'truncated'=>($data['candidates'][0]['finishReason'] ?? '') === 'MAX_TOKENS',
        'in'=>$u['promptTokenCount'] ?? null,
        // Les jetons de réflexion sont facturés comme sortie.
        'out'=>isset($u['candidatesTokenCount'])
            ? $u['candidatesTokenCount'] + ($u['thoughtsTokenCount'] ?? 0) : null
    ];
}

function call_provider(array $p, string $key, array $messages, int $maxTokens, int $timeout): array {
    if (($p['type'] ?? '') !== 'gemini') {
        return parse_openai_response(http_post_json(
            $p['base'],
            ['Content-Type: application/json', 'Authorization: Bearer '.$key],
            ['model'=>$p['model'], 'messages'=>$messages, 'temperature'=>0.3, 'max_tokens'=>$maxTokens],
            $timeout
        ));
    }

    $system = [];
    $contents = [];
    foreach ($messages as $message) {
        if ($message['role'] === 'system') { $system[] = $message['content']; continue; }
        $contents[] = [
            'role'=>$message['role'] === 'assistant' ? 'model' : 'user',
            'parts'=>[['text'=>$message['content']]]
        ];
    }

    // Clé en en-tête : elle n'apparaît pas dans les journaux d'URL.
    return parse_gemini_response(http_post_json(
        $p['base'],
        ['Content-Type: application/json', 'x-goog-api-key: '.$key],
        [
            'systemInstruction'=>['parts'=>[['text'=>implode("\n\n",$system)]]],
            'contents'=>$contents,
            'generationConfig'=>['temperature'=>0.3, 'maxOutputTokens'=>$maxTokens]
        ],
        $timeout
    ));
}

/** Tarifs en USD par million de jetons : COMM_PRICE_GROQ_IN / _OUT. */
function usage_cost(string $id, ?int $in, ?int $out): float {
    $pin = envv('COMM_PRICE_'.strtoupper($id).'_IN');
    $pout = envv('COMM_PRICE_'.strtoupper($id).'_OUT');
    if (!is_numeric($pin) || !is_numeric($pout)) return 0.0;
    return ((int)$in * (float)$pin + (int)$out * (float)$pout) / 1000000;
}

function record_api_usage(int $userId, int $conversationId, string $provider, array $p, int $elapsed, array $result): void {
    db()->prepare(
        'INSERT INTO api_usage
        (user_id,conversation_id,provider,model,latency_ms,cost_usd,input_tokens,output_tokens,created_at)
        VALUES(?,?,?,?,?,?,?,?,NOW())'
    )->execute([
        $userId, $conversationId, $provider, $p['model'], $elapsed,
        usage_cost($provider, $result['in'], $result['out']), $result['in'], $result['out']
    ]);
}

/**
 * Essaie les fournisseurs dans l'ordre, avec un budget de temps global.
 * $build reçoit l'habilitation et retourne [messages, niveau envoyé].
 */
function call_with_fallback(array $order, callable $build, int $maxTokens, int $minClearance = 0): array {
    $providers = provider_catalog();
    $errors = [];
    $deadline = microtime(true) + 90;

    foreach ($order as $id) {
        $key = provider_key($providers[$id]);
        $clearance = provider_clearance($id);
        if ($key === '' || $clearance < $minClearance) continue;

        $remaining = (int)($deadline - microtime(true));
        if ($remaining < 5) break;

        [$messages, $level] = $build($clearance);
        $started = microtime(true);

        try {
            $result = call_provider($providers[$id], $key, $messages, $maxTokens, min(45, $remaining));
            return $result + [
                'id'=>$id, 'provider'=>$providers[$id], 'level'=>$level,
                'latency_ms'=>(int)round((microtime(true)-$started)*1000),
                'failed'=>count($errors)
            ];
        } catch (Throwable $e) {
            $errors[] = $providers[$id]['label'].': '.mb_substr($e->getMessage(),0,220);
            error_log('[ATESOU failover] '.$id.' : '.mb_substr($e->getMessage(),0,250));
        }
    }

    throw new RuntimeException($errors
        ? 'Tous les fournisseurs IA ont échoué. '.implode(' | ',$errors)
        : 'Aucun fournisseur IA configuré et habilité.');
}

function owned_conversation(int $userId, int $conversationId): array {
    $q = db()->prepare('SELECT * FROM conversations WHERE id=? AND user_id=?');
    $q->execute([$conversationId,$userId]);
    $row = $q->fetch();
    if (!$row) throw new RuntimeException('Conversation introuvable.');
    return $row;
}

/** Résumé des anciens messages, lancé après la réponse par une requête séparée. */
function update_conversation_memory(int $userId, int $conversationId): bool {
    $conversation = owned_conversation($userId, $conversationId);
    $lastId = (int)$conversation['memory_last_message_id'];

    $stmt = db()->prepare(
        'SELECT id,role,content,sensitivity FROM messages
         WHERE conversation_id=? AND id>? ORDER BY id ASC'
    );
    $stmt->execute([$conversationId,$lastId]);
    $pending = $stmt->fetchAll();
    if (count($pending) <= 30) return false;

    $old = array_slice($pending, 0, min(count($pending)-20, 40));
    $previous = trim((string)($conversation['memory_summary'] ?? ''));
    $level = $previous !== '' ? (int)$conversation['memory_sensitivity'] : 0;
    $transcript = [];
    foreach ($old as $m) {
        if ((int)$m['sensitivity'] >= SENSITIVITY_LOCAL) continue;
        $level = max($level, (int)$m['sensitivity']);
        $transcript[] = ($m['role']==='assistant' ? 'ATESOU IA' : 'Utilisateur').': '.mb_substr((string)$m['content'],0,5000);
    }

    $messages = [
        ['role'=>'system','content'=>'Tu es le gestionnaire de mémoire d’ATESOU IA. Tu produis des résumés fidèles, compacts et factuels.'],
        ['role'=>'user','content'=>
            "Mets à jour le résumé de mémoire de cette conversation ATESOU.\n".
            "Conserve les faits importants, projets, décisions, préférences, contraintes, ".
            "noms de systèmes et tâches en cours. Supprime les répétitions et les détails inutiles.\n".
            "N'invente aucune information. Réponds uniquement avec le résumé actualisé, ".
            "en français, de façon compacte (maximum 1200 mots).\n\n".
            "ANCIEN RESUME :\n".($previous !== '' ? $previous : '(Aucun résumé précédent)')."\n\n".
            "NOUVEAUX ECHANGES A INTEGRER :\n".implode("\n\n",$transcript)]
    ];

    try {
        $r = call_with_fallback(provider_order(), fn(int $c) => [$messages, $level], max_output_tokens(), $level);
    } catch (Throwable $e) {
        error_log('[ATESOU memory] '.mb_substr($e->getMessage(),0,250));
        return false;
    }
    // Un résumé tronqué ne remplace pas la mémoire existante.
    if ($r['truncated']) return false;

    // La condition sur l'ancien repère évite un double résumé simultané.
    db()->prepare(
        'UPDATE conversations
         SET memory_summary=?,memory_last_message_id=?,memory_sensitivity=?,memory_updated_at=NOW()
         WHERE id=? AND user_id=? AND memory_last_message_id=?'
    )->execute([mb_substr($r['text'],0,30000), (int)$old[count($old)-1]['id'], $level, $conversationId, $userId, $lastId]);

    record_api_usage($userId, $conversationId, $r['id'], $r['provider'], $r['latency_ms'], $r);
    return true;
}

/** Messages pour un fournisseur : rien au-dessus de son habilitation. */
function build_messages(string $prompt, ?array $conversation, array $recent, array $search, int $clearance): array {
    $system =
        'Tu es l’assistant professionnel d’ATESOU. '.
        'Réponds en français sauf demande contraire. '.
        'N’invente jamais de données métier.';

    [$context, $level] = knowledge_provider_context($search, $clearance);
    if ($context !== '') $system .= "\n\n".$context;

    $summary = trim((string)($conversation['memory_summary'] ?? ''));
    if ($summary !== '' && (int)$conversation['memory_sensitivity'] <= $clearance) {
        $system .= "\n\nMEMOIRE DES ECHANGES PRECEDENTS :\n".$summary;
        $level = max($level, (int)$conversation['memory_sensitivity']);
    }

    $messages = [['role'=>'system','content'=>$system]];
    foreach ($recent as $m) {
        if (!in_array($m['role'],['user','assistant'],true) || (int)$m['sensitivity'] > $clearance) continue;
        $messages[] = ['role'=>$m['role'],'content'=>(string)$m['content']];
        $level = max($level, (int)$m['sensitivity']);
    }
    $messages[] = ['role'=>'user','content'=>$prompt];

    return [$messages, $level];
}

function ai_dispatch(string $prompt, int $conversationId, string $preferred = ''): array {
    $userId = current_user_id();
    $conversation = null;
    $recent = [];

    if ($conversationId) {
        $conversation = owned_conversation($userId, $conversationId);
        // Tout ce qui n'est pas encore résumé (plafonné), sans trou de mémoire.
        $q = db()->prepare(
            'SELECT role,content,sensitivity FROM messages
             WHERE conversation_id=? AND id>? ORDER BY id DESC LIMIT 40'
        );
        $q->execute([$conversationId, (int)$conversation['memory_last_message_id']]);
        $recent = array_reverse($q->fetchAll());
    }

    $command = function_match($prompt);
    if ($command) {
        try {
            $text = run_function(...$command)['answer'];
        } catch (Throwable $e) {
            error_log('[ATESOU fonction] '.$e->getMessage());
            $text = $e instanceof DomainException ? $e->getMessage() : 'Lecture impossible. Aucun chiffre n’est affiché.';
        }
        $r = ['text'=>$text, 'id'=>'local', 'label'=>'ATESOU · lecture directe', 'level'=>SENSITIVITY_LOCAL,
              'usage'=>null, 'failed'=>0, 'latency_ms'=>0];
    } elseif (knowledge_engine_is_business_question($prompt)) {
        $r = knowledge_engine_answer($prompt, $preferred);
    } else {
        try {
            $search = knowledge_search($prompt);
        } catch (Throwable $e) {
            error_log('[ATESOU knowledge-search] '.mb_substr($e->getMessage(), 0, 250));
            $search = [];
        }

        $r = call_with_fallback(
            provider_order($preferred),
            fn(int $clearance) => build_messages($prompt, $conversation, $recent, $search, $clearance),
            max_output_tokens()
        );
        $r['usage'] = $r;
        $r['label'] = $r['provider']['label'];
    }

    $answer = $r['text'];
    if (!empty($r['truncated'])) {
        $answer .= "\n\n[Réponse coupée : limite de longueur atteinte. Demandez « continue ».]";
    }

    // Rien n'est enregistré si tous les fournisseurs ont échoué.
    db()->beginTransaction();
    try {
        if (!$conversationId) {
            $title = mb_substr((string)preg_replace('/\s+/u',' ',$prompt),0,70);
            db()->prepare('INSERT INTO conversations(user_id,title,created_at,updated_at) VALUES(?,?,NOW(),NOW())')
                ->execute([$userId, $title ?: 'Nouvelle discussion']);
            $conversationId = (int)db()->lastInsertId();
        }
        $insert = db()->prepare(
            'INSERT INTO messages(conversation_id,role,content,provider,sensitivity,created_at)
             VALUES(?,?,?,?,?,NOW())'
        );
        // Une question n'est jamais considérée comme publique dans l'historique.
        $insert->execute([$conversationId,'user',$prompt,null,$command ? SENSITIVITY_LOCAL : ($r['level'] >= SENSITIVITY_LOCAL ? 1 : max(1,$r['level']))]);
        $insert->execute([$conversationId,'assistant',$answer,$r['id'],$r['level']]);
        db()->prepare('UPDATE conversations SET updated_at=NOW() WHERE id=?')->execute([$conversationId]);
        if ($u = $r['usage']) {
            record_api_usage($userId, $conversationId, $u['id'], $u['provider'], $u['latency_ms'], $u);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }

    return [
        'answer'=>$answer,
        'provider'=>$r['id'],
        'provider_label'=>$r['label'],
        'conversation_id'=>$conversationId,
        'latency_ms'=>$r['latency_ms'],
        'fallback_used'=>$r['failed']>0
    ];
}
