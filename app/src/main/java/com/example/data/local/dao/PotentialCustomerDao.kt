package com.example.data.local.dao

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import com.example.data.local.entity.PotentialCustomerEntity
import kotlinx.coroutines.flow.Flow

@Dao
interface PotentialCustomerDao {
    @Query("SELECT * FROM potential_customers ORDER BY lastMessageTimestamp DESC")
    fun observeAllOrderedByActivity(): Flow<List<PotentialCustomerEntity>>

    @Query("SELECT * FROM potential_customers ORDER BY lastMessageTimestamp DESC")
    suspend fun getAllOrderedByActivity(): List<PotentialCustomerEntity>

    @Query("SELECT * FROM potential_customers WHERE leadKey = :leadKey LIMIT 1")
    suspend fun getByLeadKey(leadKey: String): PotentialCustomerEntity?

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun upsert(entity: PotentialCustomerEntity)

    @Query("UPDATE potential_customers SET status = :status, updatedAt = :updatedAt WHERE leadKey = :leadKey")
    suspend fun updateStatus(leadKey: String, status: String, updatedAt: Long)

    @Query("DELETE FROM potential_customers WHERE leadKey = :leadKey")
    suspend fun deleteByLeadKey(leadKey: String)

    @Query("DELETE FROM potential_customers")
    suspend fun clearAll()
}
