package com.example.worker

import android.content.Context
import androidx.hilt.work.HiltWorker
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import dagger.assisted.Assisted
import dagger.assisted.AssistedInject

@HiltWorker
class WordPressAutoSyncWorker @AssistedInject constructor(
    @Assisted appContext: Context,
    @Assisted params: WorkerParameters,
    private val autoSyncCoordinator: WordPressAutoSyncCoordinator
) : CoroutineWorker(appContext, params) {

    override suspend fun doWork(): Result {
        val outcome = autoSyncCoordinator.runScheduledSync()
        return if (outcome.shouldRetry && runAttemptCount < MAX_RETRY_ATTEMPTS) {
            Result.retry()
        } else {
            Result.success()
        }
    }

    companion object {
        private const val MAX_RETRY_ATTEMPTS = 3
    }
}
