import sqlite3

conn = sqlite3.connect('mlflow.db')
cur = conn.cursor()
print('runs=', cur.execute("SELECT COUNT(*) FROM runs").fetchone()[0])
print('experiments=', cur.execute("SELECT COUNT(*) FROM experiments").fetchone()[0])
print('latest=', cur.execute("SELECT run_uuid, experiment_id, status FROM runs ORDER BY start_time DESC LIMIT 3").fetchall())
conn.close()
