<?php
declare(strict_types=1);

const QUESTIONS_MAX = 12;

function quick_questions(): array {
    try {
        return db()->query('SELECT id,label,prompt,position FROM quick_questions ORDER BY position,id LIMIT '.QUESTIONS_MAX)->fetchAll();
    } catch (PDOException $e) {
        // Migration 002 non appliquée : le chat reste utilisable, sans boutons.
        error_log('[ATESOU questions] '.$e->getMessage());
        return [];
    }
}

/** Ajoute (id = 0) ou modifie une question. Retourne un message d'erreur ou null. */
function save_question(int $id, string $label, string $prompt, int $position): ?string {
    $label = trim($label);
    $prompt = trim($prompt);
    if ($label === '' || $prompt === '' || mb_strlen($label) > 60 || mb_strlen($prompt) > 1000) {
        return 'Titre (60 caractères maximum) et question (1000 maximum) obligatoires.';
    }
    $position = max(0, min(999, $position));
    if (!$id && (int)db()->query('SELECT COUNT(*) FROM quick_questions')->fetchColumn() >= QUESTIONS_MAX) {
        return 'Maximum '.QUESTIONS_MAX.' questions : supprimez-en une.';
    }
    try {
        if ($id) {
            db()->prepare('UPDATE quick_questions SET label=?,prompt=?,position=? WHERE id=?')->execute([$label,$prompt,$position,$id]);
        } else {
            db()->prepare('INSERT INTO quick_questions(label,prompt,position) VALUES(?,?,?)')->execute([$label,$prompt,$position]);
        }
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') throw $e;
        return 'Ce titre existe déjà.';
    }
    return null;
}

function delete_question(int $id): void {
    db()->prepare('DELETE FROM quick_questions WHERE id=?')->execute([$id]);
}
