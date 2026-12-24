<?php
declare(strict_types=1);

require_once __DIR__ . '/member-feed.php';

/**
 * The Word for Today card on the member home and Word for Today pages: verse, reflection, prayer, sharing,
 * the "Amen, I have read it" button that records the day, and the member's week. Needs includes/member-content-functions.php.
 */
function member_word_card(array $word, ?array $reading, ?array $amen, bool $linkToMore = true): void
{
    $e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $share = '"' . $word['verse_text'] . '" - ' . $word['reference'] . ' (' . $word['translation'] . ')';
    ?>
    <section class="mw-hero">
        <div class="mw-hero-main">
            <span class="mw-tag"><i class="fas fa-book-bible" aria-hidden="true"></i> The Word for Today</span>
            <blockquote><?= $e($word['verse_text']) ?></blockquote>
            <p class="mw-ref"><?= $e($word['reference']) ?> <span><?= $e($word['translation']) ?></span></p>
            <?php if ($reading): ?>
            <div class="mw-confirm">
                <?php if ($reading['read_today']): ?>
                <span class="mw-read"><i class="fas fa-circle-check" aria-hidden="true"></i> Amen. You have read today's Word.</span>
                <?php else: ?>
                <form method="post" action="<?= $e(BASE_URL . 'member/daily-word.php') ?>">
                    <input type="hidden" name="csrf_token" value="<?= $e(member_csrf()) ?>">
                    <input type="hidden" name="back" value="<?= $linkToMore ? 'home' : 'word' ?>">
                    <button type="submit" class="mp-start"><i class="fas fa-hands-praying" aria-hidden="true"></i> Amen, I have read it</button>
                </form>
                <?php endif; ?>
                <?php if ($amen && $amen['count'] > 0): ?><small><?= number_format($amen['count']) ?> <?= $amen['count'] === 1 ? 'member has' : 'members have' ?> said Amen today</small><?php endif; ?>
            </div>
            <?php endif; ?>
            <div class="mw-actions">
                <?php if ($reading === null) member_amen_button('word', church_now()->format('Y-m-d'), $amen, 'mw-pill'); member_share_button($share, 'mw-pill'); ?>
                <button type="button" class="mw-pill" data-copy-word="<?= $e($share) ?>"><i class="fas fa-copy" aria-hidden="true"></i> <span>Copy</span></button>
                <a class="mw-pill" href="<?= $e(BASE_URL . 'member/notebook.php') ?>"><i class="fas fa-pen" aria-hidden="true"></i> Write a note</a>
                <?php if ($linkToMore): ?><a class="mw-pill" href="<?= $e(BASE_URL . 'member/daily-word.php') ?>"><i class="fas fa-book-open" aria-hidden="true"></i> More verses</a><?php endif; ?>
            </div>
        </div>
        <?php if ($word['reflection'] !== '' || $word['prayer_point'] !== ''): ?>
        <div class="mw-hero-side">
            <?php if ($word['reflection'] !== ''): ?><h4><i class="fas fa-lightbulb" aria-hidden="true"></i> Think about it</h4><p><?= nl2br($e($word['reflection'])) ?></p><?php endif; ?>
            <?php if ($word['prayer_point'] !== ''): ?><h4><i class="fas fa-praying-hands" aria-hidden="true"></i> Pray</h4><p><?= nl2br($e($word['prayer_point'])) ?></p><?php endif; ?>
        </div>
        <?php endif; ?>
    </section>
    <?php if ($reading): ?>
    <section class="mw-week">
        <div class="mw-week-text">
            <strong><?= $e($reading['message']) ?></strong>
            <span>This month: <?= (int)$reading['month'] ?> <?= $reading['month'] === 1 ? 'day' : 'days' ?><?php if ($linkToMore): ?> · <a href="<?= $e(BASE_URL . 'member/daily-word.php#progress') ?>">See my progress</a><?php endif; ?></span>
        </div>
        <ol class="mw-days">
            <?php foreach ($reading['week'] as $day): ?>
            <li class="<?= $day['read'] ? 'read' : '' ?><?= $day['today'] ? ' today' : '' ?>"><span><?= $day['read'] ? '<i class="fas fa-check" aria-hidden="true"></i>' : '' ?></span><small><?= $e(date('D', strtotime($day['date']))) ?></small><b class="mw-sr"><?= $day['read'] ? 'read' : 'not read' ?></b></li>
            <?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>
    <?php
}
