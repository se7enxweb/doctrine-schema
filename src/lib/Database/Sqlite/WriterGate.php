<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\DoctrineSchema\Database\Sqlite;

/**
 * The queue of the writers of one SQLite database, about in the order they came.
 *
 * SQLite allows one writer at a time, and its own wait lets newcomers overtake those who have waited longest. A writer
 * therefore takes an exclusive lock on <database>.writer-lock before it starts, and holds a shared lock on
 * <database>.writer-queue while it waits: a writer that finds the first free but others waiting lets them go first.
 * Exponential's SQLite driver follows the same rules on the same files.
 *
 * The gate gives order, not safety: that comes from BEGIN IMMEDIATE. Without a usable lock file SQLite's own wait does
 * the queueing. The operating system releases the locks of a process that ends, so a crash cannot block the queue.
 */
final class WriterGate
{
    /** How long a writer leaves the free gate to those already waiting, in seconds. */
    private const HANDOFF = 0.03;

    /** @var array<string, int> the gates held in this process, with its process id */
    private static $heldHere = [];

    /** @var string */
    private $database;

    /** @var string */
    private $lockDirectory;

    /** @var resource|null */
    private $gate;

    /** @var resource|null */
    private $queue;

    /** @var int|null the process that opened the files; a forked child must not use its parent's */
    private $pid;

    /** @var bool */
    private $held = false;

    /**
     * @param string $database a path from {@see LockFiles::resolve()}, an empty string for none
     */
    public function __construct(
        string $database,
        string $lockDirectory = ''
    ) {
        $this->database = $database;
        $this->lockDirectory = $lockDirectory;
    }

    public function isHeld(): bool
    {
        return $this->held && $this->pid === getmypid();
    }

    /**
     * Waits in line until $deadline.
     *
     * @return bool false when the time ran out; true when the caller may go on, with the gate or without a usable one
     *
     * @throws HeldBySameProcessException
     */
    public function acquire(float $deadline): bool
    {
        if ($this->isHeld()) {
            return true;
        }

        $this->open();
        if ($this->gate === null) {
            return true;
        }

        if ((self::$heldHere[LockFiles::key($this->database)] ?? null) === getmypid()) {
            throw new HeldBySameProcessException();
        }

        $start = microtime(true);
        $handoffUntil = 0.0;
        $state = $this->tryLock($this->gate);
        if ($state === true && $this->isAnyoneWaiting()) {
            flock($this->gate, LOCK_UN);
            $handoffUntil = $start + self::HANDOFF;
            $state = false;
        }

        if ($state === false) {
            // for example Exponential's driver behind the LegacyBridge
            if ($handoffUntil === 0.0 && $this->gate !== null && ProcessLocks::hasFileLocked($this->gate)) {
                throw new HeldBySameProcessException();
            }

            if ($this->queue !== null) {
                flock($this->queue, LOCK_SH);
            }

            try {
                $state = $this->waitInLine($start, $handoffUntil, $deadline);
            } finally {
                if ($this->queue !== null) {
                    flock($this->queue, LOCK_UN);
                }
            }

            if ($state === false) {
                return false;
            }
        }

        if ($state === true) {
            $this->held = true;
            self::$heldHere[LockFiles::key($this->database)] = (int)getmypid();
        }

        return true;
    }

    public function release(): void
    {
        // A forked child shares its parent's open file: unlocking it there would take the lock from the parent
        if ($this->isHeld() && $this->gate !== null) {
            flock($this->gate, LOCK_UN);
            unset(self::$heldHere[LockFiles::key($this->database)]);
        }

        $this->held = false;
    }

    /**
     * @return bool|null null when the lock file cannot be locked at all
     */
    private function waitInLine(
        float $start,
        float $handoffUntil,
        float $deadline
    ): ?bool {
        while (true) {
            $now = microtime(true);
            if ($now >= $handoffUntil) {
                $state = $this->gate !== null ? $this->tryLock($this->gate) : null;
                if ($state !== false) {
                    return $state;
                }
            }

            if ($now >= $deadline) {
                return false;
            }

            usleep(self::pause($now - $start));
        }
    }

    /**
     * The pause before the next try, in microseconds: short at first, longer while the wait grows, and shorter again
     * for a writer that has waited a second, so that it goes before those that came after it.
     */
    private static function pause(float $waited): int
    {
        if ($waited < 0.02) {
            return random_int(1000, 2000);
        }

        return $waited >= 0.2 && $waited < 1 ? random_int(8000, 15000) : random_int(3000, 6000);
    }

    private function isAnyoneWaiting(): bool
    {
        if ($this->queue === null) {
            return false;
        }

        $state = $this->tryLock($this->queue);
        if ($state === true) {
            flock($this->queue, LOCK_UN);
        }

        return $state === false;
    }

    /**
     * @param resource $file
     *
     * @return bool|null true: locked; false: someone else has it; null: this file cannot be locked (some network disks)
     */
    private function tryLock($file): ?bool
    {
        $wouldBlock = 0;
        if (flock($file, LOCK_EX | LOCK_NB, $wouldBlock)) {
            return true;
        }

        return $wouldBlock === 1 ? false : null;
    }

    private function open(): void
    {
        $pid = (int)getmypid();
        if ($this->pid === $pid) {
            return;
        }

        $this->pid = $pid;
        $this->held = false;
        if ($this->database !== '' && $this->lockDirectory !== '' && !is_dir($this->lockDirectory)) {
            $created = self::withUmask(0002, function (): bool {
                return @mkdir($this->lockDirectory, 0775, true);
            });
            if ($created) {
                $this->giveToOwnerOfDatabase($this->lockDirectory);
            }
        }

        $this->gate = $this->openFile(LockFiles::GATE);
        $this->queue = $this->openFile(LockFiles::QUEUE);
    }

    /**
     * @return resource|null
     */
    private function openFile(string $suffix)
    {
        $path = LockFiles::path($this->database, $suffix, $this->lockDirectory);
        if ($path === '') {
            return null;
        }

        // Reading is enough to lock, so a file another user created works as well
        $file = $this->createFile($path) ?: @fopen($path, 'c') ?: @fopen($path, 'r');

        return $file ?: null;
    }

    /**
     * Creates a lock file that every user of the database can use, with the database's owner and rights. A command run
     * by root, or with a strict umask, would otherwise shut the web server out of the queue. SQLite does the same for
     * its "-wal" and "-shm" files.
     *
     * @return resource|false false when the file is there already or cannot be created
     */
    private function createFile(string $path)
    {
        clearstatcache(true, $this->database);
        $rights = @fileperms($this->database);
        if ($rights === false || file_exists($path)) {
            return false;
        }

        // "x" never opens a link someone else has put there, and the rights are right from the start
        $file = self::withUmask(0777 & ~$rights, static function () use ($path) {
            return @fopen($path, 'x');
        });
        if ($file !== false) {
            $this->giveToOwnerOfDatabase($path);
        }

        return $file;
    }

    private function giveToOwnerOfDatabase(string $path): void
    {
        $owner = @fileowner($this->database);
        $group = @filegroup($this->database);
        if ($owner === false || $group === false || !function_exists('lchown')) {
            return;
        }

        if ($group !== @filegroup($path)) {
            @lchgrp($path, $group);
        }

        // only root may do this
        if ($owner !== @fileowner($path)) {
            @lchown($path, $owner);
        }
    }

    /**
     * @return mixed what $action returns
     */
    private static function withUmask(
        int $umask,
        callable $action
    ) {
        if (PHP_ZTS) {
            // The umask belongs to the process, so it would change for the other threads as well
            return $action();
        }

        $before = umask($umask);
        try {
            return $action();
        } finally {
            umask($before);
        }
    }
}
