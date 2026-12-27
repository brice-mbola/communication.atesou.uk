<?php
declare(strict_types=1);

require_once __DIR__.'/knowledge-search.php';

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

function provider_order(): array {
    return ['nvidia','gemini','vaaya','groq'];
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

function http_post_json(string $url, array $headers, array $payload): array {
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
        CURLOPT_CONNECTTIMEOUT=>12,
        CURLOPT_TIMEOUT=>60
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

        throw new RuntimeException(
            'HTTP '.$status.' : '.mb_substr((string)$msg,0,220)
        );
    }

    if (!is_array($data)) {
        throw new RuntimeException('Réponse JSON invalide.');
    }

    return $data;
}

function call_openai_compatible(
    array $p,
    string $key,
    array $messages,
    int $maxTokens=1200
): string {
    $data = http_post_json(
        $p['base'],
        [
            'Content-Type: application/json',
            'Authorization: Bearer '.$key
        ],
        [
            'model'=>$p['model'],
            'messages'=>$messages,
            'temperature'=>0.3,
            'max_tokens'=>$maxTokens
        ]
    );

    $text = $data['choices'][0]['message']['content'] ?? null;

    if (is_array($text)) {
        $text = implode("\n",array_map(
            fn($x)=>is_array($x) ? ($x['text'] ?? '') : '',
            $text
        ));
    }

    if (!is_string($text) || trim($text)==='') {
        throw new RuntimeException('Aucun texte retourné.');
    }

    return trim($text);
}

function call_gemini(
    array $p,
    string $key,
    array $messages,
    int $maxTokens=1200
): string {
    $system = 'Tu es l’assistant professionnel d’ATESOU. Réponds en français sauf demande contraire. N’invente jamais de données métier.';
    $contents = [];

    foreach ($messages as $message) {
        $role = $message['role'] ?? 'user';
        $content = (string)($message['content'] ?? '');

        if ($role === 'system') {
            $system .= "\n\n".$content;
            continue;
        }

        $contents[] = [
            'role'=>$role === 'assistant' ? 'model' : 'user',
            'parts'=>[['text'=>$content]]
        ];
    }

    $url = $p['base'].'?key='.rawurlencode($key);

    $data = http_post_json(
        $url,
        ['Content-Type: application/json'],
        [
            'systemInstruction'=>[
                'parts'=>[['text'=>$system]]
            ],
            'contents'=>$contents,
            'generationConfig'=>[
                'temperature'=>0.3,
                'maxOutputTokens'=>$maxTokens
            ]
        ]
    );

    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

    if (!is_string($text) || trim($text)==='') {
        throw new RuntimeException('Gemini n’a retourné aucun texte.');
    }

    return trim($text);
}

function call_provider(
    array $p,
    string $key,
    array $messages,
    int $maxTokens=1200
): string {
    if (($p['type'] ?? '') === 'gemini') {
        return call_gemini($p,$key,$messages,$maxTokens);
    }

    return call_openai_compatible($p,$key,$messages,$maxTokens);
}

function record_api_usage(
    int $userId,
    int $conversationId,
    string $provider,
    array $p,
    int $elapsed
): void {
    db()->prepare(
        'INSERT INTO api_usage
        (user_id,conversation_id,provider,model,latency_ms,cost_usd,created_at)
        VALUES(?,?,?,?,?,0,NOW())'
    )->execute([
        $userId,
        $conversationId,
        $provider,
        $p['model'],
        $elapsed
    ]);
}

function format_memory_messages(array $rows): array {
    $messages = [];

    foreach ($rows as $row) {
        $role = $row['role'] ?? '';
        if (!in_array($role,['user','assistant'],true)) {
            continue;
        }

        $messages[] = [
            'role'=>$role,
            'content'=>(string)$row['content']
        ];
    }

    return $messages;
}

function update_conversation_memory(
    int $userId,
    int $conversationId,
    array $providers,
    array $keys
): bool {
    $stmt = db()->prepare(
        'SELECT memory_summary,memory_last_message_id
         FROM conversations WHERE id=? AND user_id=?'
    );
    $stmt->execute([$conversationId,$userId]);
    $conversation = $stmt->fetch();

    if (!$conversation) {
        return false;
    }

    $lastSummaryId = (int)$conversation['memory_last_message_id'];

    $stmt = db()->prepare(
        'SELECT id,role,content
         FROM messages
         WHERE conversation_id=? AND id>?
         ORDER BY id ASC'
    );
    $stmt->execute([$conversationId,$lastSummaryId]);
    $pending = $stmt->fetchAll();

    // On conserve les 20 derniers messages détaillés.
    // Le résumé est déclenché par lots pour éviter un appel supplémentaire à chaque tour.
    if (count($pending) <= 30) {
        return false;
    }

    $oldCount = count($pending)-20;
    $oldMessages = array_slice($pending,0,$oldCount);

    if (!$oldMessages) {
        return false;
    }

    $previousSummary = trim((string)($conversation['memory_summary'] ?? ''));

    $transcript = [];
    foreach ($oldMessages as $m) {
        $role = $m['role']==='assistant' ? 'ATESOU IA' : 'Utilisateur';
        $transcript[] = $role.': '.mb_substr((string)$m['content'],0,5000);
    }

    $summaryPrompt =
        "Mets à jour le résumé de mémoire de cette conversation ATESOU.\n".
        "Conserve les faits importants, projets, décisions, préférences, contraintes, ".
        "noms de systèmes et tâches en cours. Supprime les répétitions et les détails inutiles.\n".
        "N'invente aucune information. Réponds uniquement avec le résumé actualisé, ".
        "en français, de façon compacte (maximum 1200 mots).\n\n".
        "ANCIEN RESUME :\n".
        ($previousSummary !== '' ? $previousSummary : '(Aucun résumé précédent)')."\n\n".
        "NOUVEAUX ECHANGES A INTEGRER :\n".
        implode("\n\n",$transcript);

    $summaryMessages = [
        [
            'role'=>'system',
            'content'=>'Tu es le gestionnaire de mémoire d’ATESOU IA. Tu produis des résumés fidèles, compacts et factuels.'
        ],
        ['role'=>'user','content'=>$summaryPrompt]
    ];

    foreach (provider_order() as $id) {
        if (empty($keys[$id])) {
            continue;
        }

        $started = microtime(true);

        try {
            $summary = call_provider(
                $providers[$id],
                $keys[$id],
                $summaryMessages,
                500
            );

            $elapsed = (int)round((microtime(true)-$started)*1000);
            $lastOldId = (int)$oldMessages[count($oldMessages)-1]['id'];

            db()->prepare(
                'UPDATE conversations
                 SET memory_summary=?,memory_last_message_id=?,memory_updated_at=NOW()
                 WHERE id=? AND user_id=?'
            )->execute([
                mb_substr($summary,0,30000),
                $lastOldId,
                $conversationId,
                $userId
            ]);

            record_api_usage(
                $userId,
                $conversationId,
                $id,
                $providers[$id],
                $elapsed
            );

            return true;

        } catch (Throwable $e) {
            error_log(
                '[ATESOU memory] '.$id.' : '.mb_substr($e->getMessage(),0,250)
            );
        }
    }

    // La mémoire ne doit pas bloquer une conversation si le résumé échoue.
    return false;
}

function ai_dispatch(string $prompt, int $conversationId): array {
    $userId = current_user_id();
    $providers = provider_catalog();
    $keys = [];

    foreach (provider_order() as $id) {
        $keys[$id] = provider_key($providers[$id]);
    }

    $configured = array_filter($keys,fn($key)=>$key!=='');
    if (!$configured) {
        throw new RuntimeException('Aucun fournisseur IA configuré.');
    }

    if ($conversationId) {
        $q = db()->prepare(
            'SELECT id FROM conversations WHERE id=? AND user_id=?'
        );
        $q->execute([$conversationId,$userId]);

        if (!$q->fetch()) {
            throw new RuntimeException('Conversation introuvable.');
        }
    } else {
        $title = mb_substr(
            preg_replace('/\s+/u',' ',$prompt),
            0,
            70
        );

        db()->prepare(
            'INSERT INTO conversations(user_id,title,created_at,updated_at)
             VALUES(?,?,NOW(),NOW())'
        )->execute([
            $userId,
            $title ?: 'Nouvelle discussion'
        ]);

        $conversationId = (int)db()->lastInsertId();
    }

    // Le message utilisateur est enregistré une seule fois.
    db()->prepare(
        'INSERT INTO messages(conversation_id,role,content,created_at)
         VALUES(?,?,?,NOW())'
    )->execute([$conversationId,'user',$prompt]);

    // Détection métier avant le résumé : les échanges métier ne sont
    // jamais envoyés au fournisseur de résumé mémoire.
    $isKnowledgeQuestion = knowledge_engine_is_business_question($prompt);

    // Les résumés généraux conservent le comportement historique.
    $memoryUpdated = false;
    if (!$isKnowledgeQuestion) {
        $memoryUpdated = update_conversation_memory(
            $userId,
            $conversationId,
            $providers,
            $keys
        );
    }

    // Lecture du résumé actualisé.
    $q = db()->prepare(
        'SELECT memory_summary FROM conversations
         WHERE id=? AND user_id=?'
    );
    $q->execute([$conversationId,$userId]);
    $summary = trim((string)($q->fetchColumn() ?: ''));

    // Les 20 derniers messages détaillés.
    $q = db()->prepare(
        'SELECT role,content
         FROM messages
         WHERE conversation_id=?
         ORDER BY id DESC
         LIMIT 20'
    );
    $q->execute([$conversationId]);
    $recent = array_reverse($q->fetchAll());

    // Les questions métier passent par le moteur local.
    // Le PlanBuilder reçoit seulement la question et le schéma.
    if ($isKnowledgeQuestion) {
        try {
            return knowledge_engine_dispatch(
                $prompt,
                $userId,
                $conversationId,
                $providers,
                $keys
            );
        } catch (Throwable $e) {
            error_log('[ATESOU Knowledge Engine V2] '.$e->getMessage());

            $answer = "Je n'ai pas pu établir un résultat métier suffisamment fiable. ".
                "Le moteur a refusé le plan ou n'a pas pu vérifier les données. ".
                "Aucun chiffre non vérifié ne sera affiché.";

            db()->prepare(
                'INSERT INTO messages(conversation_id,role,content,provider,created_at)
                 VALUES(?,?,?,?,NOW())'
            )->execute([$conversationId,'assistant',$answer,'local']);

            db()->prepare(
                'UPDATE conversations SET updated_at=NOW() WHERE id=?'
            )->execute([$conversationId]);

            return [
                'answer'=>$answer,
                'provider'=>'local',
                'provider_label'=>'ATESOU IA · contrôle de sécurité',
                'conversation_id'=>$conversationId,
                'latency_ms'=>0,
                'fallback_used'=>false,
                'memory_summary_updated'=>false
            ];
        }
    }

    $system =
        'Tu es l’assistant professionnel d’ATESOU. '.
        'Réponds en français sauf demande contraire. '.
        'N’invente jamais de données métier.';

    // Recherche locale : aucun résultat n'est partagé sans autorisation.
    try {
        $knowledgeResults = knowledge_search($prompt, [
            'max_results' => 6,
            'max_context_chars' => 6000
        ]);

        $knowledgeContext = knowledge_provider_context(
            $knowledgeResults,
            6000
        );

        if ($knowledgeContext !== '') {
            $system .= "\n\n".$knowledgeContext;
        }
    } catch (Throwable $e) {
        // Une erreur de recherche ne doit pas interrompre le chat.
        error_log(
            '[ATESOU knowledge-search] '.mb_substr($e->getMessage(), 0, 250)
        );
    }

    if ($summary !== '') {
        $system .= "\n\nMEMOIRE DES ECHANGES PRECEDENTS :\n".$summary;
    }

    $messages = [
        ['role'=>'system','content'=>$system]
    ];

    foreach (format_memory_messages($recent) as $message) {
        $messages[] = $message;
    }

    // Basculement automatique entre les fournisseurs.
    $errors = [];
    $chosen = null;
    $answer = '';
    $elapsed = 0;

    foreach (provider_order() as $id) {
        if (empty($keys[$id])) {
            continue;
        }

        $started = microtime(true);

        try {
            $answer = call_provider(
                $providers[$id],
                $keys[$id],
                $messages,
                1200
            );

            $elapsed = (int)round((microtime(true)-$started)*1000);
            $chosen = $id;
            break;

        } catch (Throwable $e) {
            $errors[] = $providers[$id]['label'].': '.
                mb_substr($e->getMessage(),0,220);

            error_log(
                '[ATESOU failover] '.$id.' : '.
                mb_substr($e->getMessage(),0,250)
            );
        }
    }

    if ($chosen === null) {
        throw new RuntimeException(
            'Tous les fournisseurs IA ont échoué. '.
            implode(' | ',$errors)
        );
    }

    // Enregistrement de la réponse uniquement après succès.
    db()->prepare(
        'INSERT INTO messages(conversation_id,role,content,provider,created_at)
         VALUES(?,?,?,?,NOW())'
    )->execute([
        $conversationId,
        'assistant',
        $answer,
        $chosen
    ]);

    db()->prepare(
        'UPDATE conversations SET updated_at=NOW() WHERE id=?'
    )->execute([$conversationId]);

    record_api_usage(
        $userId,
        $conversationId,
        $chosen,
        $providers[$chosen],
        $elapsed
    );

    return [
        'answer'=>$answer,
        'provider'=>$chosen,
        'provider_label'=>$providers[$chosen]['label'],
        'conversation_id'=>$conversationId,
        'latency_ms'=>$elapsed,
        'fallback_used'=>count($errors)>0,
        'memory_summary_updated'=>$memoryUpdated
    ];
}
