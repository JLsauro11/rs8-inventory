#!/usr/bin/env python3
"""Offline query integration: execute the real PHP-generated SQL against an isolated
SQLite fixture with a small MySQL-function compatibility layer. Not a live MySQL test.
Run: python3 tests/global_search_notifications_v699.test.py
"""
import datetime as dt
import json
import re
import sqlite3
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
NOW = '2026-11-24 13:30:00'

def connect(path):
    c = sqlite3.connect(path)
    c.row_factory = sqlite3.Row
    c.create_function('CONCAT', -1, lambda *v: None if None in v else ''.join(map(str,v)))
    c.create_function('CONCAT_WS', -1, lambda sep,*v: sep.join(str(x) for x in v if x is not None))
    c.create_function('LOCATE', 2, lambda n,h: str(h).find(str(n))+1 if h is not None and n is not None else 0)
    c.create_function('IF',3,lambda p,a,b: a if p else b)
    c.create_function('FORMAT',2,lambda n,p: f'{float(n):,.{int(p)}f}' if n is not None else None)
    c.create_function('DATE_FORMAT',2,lambda v,f: dt.datetime.fromisoformat(v).strftime(f.replace('%i','%M').replace('%h','%I')) if v else None)
    c.create_function('NOW',0,lambda:NOW)
    return c

def bridge(path):
    with connect(path) as c:
        for line in sys.stdin:
            try:
                obj=json.loads(line)
                sql=re.sub(r'DATE_SUB\(NOW\(\),INTERVAL 90 DAY\)',"datetime(NOW(),'-90 days')",obj['sql'])
                if 'INFORMATION_SCHEMA.COLUMNS' in sql and 'notification_reads' in sql: rows=[{'COUNT(*)':3}]
                elif 'INFORMATION_SCHEMA.STATISTICS' in sql and 'notification_reads' in sql: rows=[{'COUNT(*)':2}]
                else: rows=[dict(x) for x in c.execute(sql,obj.get('params',[]))]
                print(json.dumps({'rows':rows}),flush=True)
            except Exception as e:
                print(json.dumps({'error':str(e)}),flush=True)

if len(sys.argv)>1 and sys.argv[1]=='--query':
    bridge(sys.argv[2]);sys.exit()

PHP=r'''
$root=getenv('RS8_TEST_ROOT');$role=getenv('RS8_TEST_ROLE');$uid=(int)getenv('RS8_TEST_UID');$loc=(int)getenv('RS8_TEST_LOC');
function all(string $sql,array $args=[]):array {
  static $process=null,$pipes=null;
  if($process===null){
    $process=proc_open([getenv('RS8_TEST_PYTHON'),getenv('RS8_TEST_SCRIPT'),'--query',getenv('RS8_TEST_DB')],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    register_shutdown_function(static function()use(&$process,&$pipes){fclose($pipes[0]);fclose($pipes[1]);fclose($pipes[2]);proc_close($process);});
  }
  fwrite($pipes[0],json_encode(['sql'=>$sql,'params'=>$args],JSON_THROW_ON_ERROR)."\n");fflush($pipes[0]);
  $output=fgets($pipes[1]);if($output===false)throw new RuntimeException('Query adapter closed.');
  $data=json_decode($output,true,512,JSON_THROW_ON_ERROR);
  if(isset($data['error']))throw new RuntimeException($sql.'\n'.$data['error']);
  return $data['rows'];
}
function scalar(string $sql,array $args=[]):mixed{return array_values(all($sql,$args)[0]??[])[0]??null;}
function me():array{return ['id'=>$GLOBALS['uid'],'role'=>$GLOBALS['role']];}
function u_id():int{return $GLOBALS['uid'];}
function is_role(string ...$roles):bool{return in_array($GLOBALS['role'],$roles,true);}
function can_supervise():bool{return is_role('admin','warehouse_supervisor');}
function can_transact():bool{return is_role('admin','warehouse_supervisor','admin_officer');}
function scope_condition(string $c):string{return $c.' IN ('.$GLOBALS['loc'].')';}
function admin_all_locations():bool{return is_role('admin');}
function warehouse_schema_ready():bool{return true;}
function rs8_prechecked_schema_ready():bool{return true;}
function rs8_adjustments_schema_ready():bool{return true;}
function rs8_intake_schema_ready():bool{return true;}
function rs8_supervisor_schema_ready():bool{return true;}
function warehouse_options():array{return [['id'=>1,'name'=>'OPC'],['id'=>2,'name'=>'Bulacan']];}
function rs8_filter_window(array $input):array{return ['mode'=>'all','from'=>'','to'=>'','end_exclusive'=>''];}
function url(string $page,array $more=[]):string{return 'index.php?'.http_build_query(['page'=>$page]+$more);}
require $root.'/app/notifications_v699.php';
require $root.'/app/reports_v668.php';
if(getenv('RS8_TEST_MODE')==='feed') echo json_encode(rs8_notifications_feed(),JSON_THROW_ON_ERROR);
else {
 $search=getenv('RS8_TEST_SEARCH');$spec=rs8_export_spec('ledger',['search'=>$search]);
 $rows=all($spec['sql'],$spec['params']);
 $parts=[scope_condition('b.location_id')];$args=[];rs8_ledger_add_search($parts,$args,$search);
 $base=' FROM stock_movements m JOIN products p ON p.id=m.product_id JOIN bins b ON b.id=m.bin_id JOIN locations l ON l.id=b.location_id JOIN users u ON u.id=m.created_by WHERE '.implode(' AND ',$parts);
 $count=scalar('SELECT COUNT(*)'.$base,$args);
 $page=all('SELECT m.id,p.name'.$base.' ORDER BY m.created_at ASC,m.id ASC LIMIT 50 OFFSET 0',$args);
 echo json_encode(['count'=>$count,'page'=>$page,'export'=>$rows,'params'=>$spec['params']],JSON_THROW_ON_ERROR);
}
'''

def run(path,role,uid,loc,mode='feed',search=''):
    import os
    env=os.environ.copy();env.update(RS8_TEST_ROOT=str(ROOT),RS8_TEST_ROLE=role,RS8_TEST_UID=str(uid),RS8_TEST_LOC=str(loc),RS8_TEST_MODE=mode,RS8_TEST_SEARCH=search,RS8_TEST_SCRIPT=str(Path(__file__).resolve()),RS8_TEST_DB=str(path),RS8_TEST_PYTHON=sys.executable)
    p=subprocess.run(['php','-r',PHP],env=env,capture_output=True,text=True,check=True)
    return json.loads(p.stdout)

def fixture(path):
    with connect(path) as c:
        c.executescript('''
        CREATE TABLE users(id INTEGER PRIMARY KEY,full_name TEXT,role TEXT);
        CREATE TABLE locations(id INTEGER PRIMARY KEY,code TEXT,name TEXT);
        CREATE TABLE bins(id INTEGER PRIMARY KEY,location_id INTEGER,code TEXT,type TEXT);
        CREATE TABLE products(id INTEGER PRIMARY KEY,name TEXT,sku TEXT);
        CREATE TABLE receivings(id INTEGER PRIMARY KEY,location_id INTEGER,doc_no TEXT,expected_ref TEXT,created_by INTEGER,status TEXT,workflow_mode TEXT,created_at TEXT);
        CREATE TABLE outbounds(id INTEGER PRIMARY KEY,location_id INTEGER,doc_no TEXT,request_ref TEXT,created_by INTEGER,status TEXT,workflow_mode TEXT,created_at TEXT,dr_voided INTEGER);
        CREATE TABLE return_cases(id INTEGER PRIMARY KEY,outbound_id INTEGER,doc_no TEXT,created_by INTEGER,status TEXT,created_at TEXT);
        CREATE TABLE audits(id INTEGER PRIMARY KEY,bin_id INTEGER,audit_no TEXT,created_by INTEGER,counted_by INTEGER,status TEXT,created_at TEXT);
        CREATE TABLE inventory_adjustments(id INTEGER PRIMARY KEY,location_id INTEGER,doc_no TEXT,created_by INTEGER,status TEXT,created_at TEXT);
        CREATE TABLE product_intake_drafts(id INTEGER PRIMARY KEY,location_id INTEGER,created_by INTEGER,status TEXT,created_at TEXT,updated_at TEXT,document_ref TEXT);
        CREATE TABLE product_intake_lines(id INTEGER PRIMARY KEY,draft_id INTEGER,status TEXT,supervisor_by INTEGER);
        CREATE TABLE cancellation_requests(id INTEGER PRIMARY KEY,record_type TEXT,record_id INTEGER,location_id INTEGER,reason TEXT,status TEXT,created_at TEXT,review_note TEXT,reviewed_at TEXT,reviewed_by INTEGER,requested_by INTEGER);
        CREATE TABLE activity_log(id INTEGER PRIMARY KEY,user_id INTEGER,action TEXT,entity_type TEXT,entity_id INTEGER,details TEXT,created_at TEXT);
        CREATE TABLE stock_movements(id INTEGER PRIMARY KEY,product_id INTEGER,bin_id INTEGER,created_by INTEGER,source_type TEXT,source_id INTEGER,reference_no TEXT,movement_type TEXT,qty_change INTEGER,notes TEXT,created_at TEXT);
        CREATE TABLE receipt_documents(id INTEGER PRIMARY KEY,record_id INTEGER,direction TEXT,document_ref TEXT);
        CREATE TABLE notification_reads(user_id INTEGER,notification_key TEXT,read_at TEXT,PRIMARY KEY(user_id,notification_key));
        ATTACH DATABASE ':memory:' AS INFORMATION_SCHEMA;
        ''')
        # SQLite attached metadata cannot persist between connections, use compatibility views in bridge instead.
        c.executemany('INSERT INTO users VALUES(?,?,?)',[(1,'Admin','admin'),(2,'OPC Supervisor','warehouse_supervisor'),(3,'OPC Officer','admin_officer'),(4,'Bulacan Supervisor','warehouse_supervisor'),(5,'Other OPC Officer','admin_officer')])
        c.executemany('INSERT INTO locations VALUES(?,?,?)',[(1,'OPC','Warehouse OPC'),(2,'BUL','Warehouse Bulacan')])
        c.executemany('INSERT INTO bins VALUES(?,?,?,?)',[(1,1,'MAIN','available'),(2,2,'MAIN','available')])
        c.executemany('INSERT INTO products VALUES(?,?,?)',[(1,'Common part','C-1'),(2,'Late page needle 100%','NEEDLE-2')])
        c.executemany('INSERT INTO stock_movements VALUES(?,?,?,?,?,?,?,?,?,?,?)',[(i,2 if i in (121,122,123,336) else 1,2 if i==336 else 1,3,'opening',1,'OPEN-000014','opening_balance',1,'',f'2026-11-18 09:{(i-1)//60:02d}:{(i-1)%60:02d}') for i in range(1,337)])
        c.execute("INSERT INTO receivings VALUES(10,1,'REC-10','IR-10',3,'counted','prechecked',?)",(NOW,))
        c.execute("INSERT INTO receivings VALUES(11,2,'REC-11','IR-11',5,'counted','prechecked',?)",(NOW,))
        c.execute("INSERT INTO outbounds VALUES(20,1,'REQ-20','DR-20',3,'requested','prechecked',?,0)",(NOW,))
        c.execute("INSERT INTO outbounds VALUES(21,1,'REQ-21','DR-21',3,'dispatched','prechecked',?,0)",(NOW,))
        c.execute("INSERT INTO outbounds VALUES(22,1,'REQ-22','DR-22',3,'requested','prechecked',?,0)",(NOW,))
        c.execute("INSERT INTO return_cases VALUES(30,21,'RET-30',3,'inspected',?)",(NOW,))
        c.execute("INSERT INTO audits VALUES(40,1,'AUD-40',3,3,'pending_approval',?)",(NOW,))
        c.execute("INSERT INTO inventory_adjustments VALUES(50,1,'ADJ-50',3,'pending_approval',?)",(NOW,))
        c.execute("INSERT INTO inventory_adjustments VALUES(51,1,'ADJ-51',3,'rejected',?)",(NOW,))
        c.execute("INSERT INTO activity_log VALUES(100,2,'adjustment_rejected','adjustment',51,'Count is stale',?)",(NOW,))
        c.execute("INSERT INTO product_intake_drafts VALUES(60,1,3,'pending_supervisor',?,?,'INV-PROD-60')",(NOW,NOW))
        c.execute("INSERT INTO product_intake_lines VALUES(61,60,'pending_supervisor',NULL)")
        c.execute("INSERT INTO cancellation_requests VALUES(70,'outbound',22,1,'Wrong document','pending',?,NULL,NULL,NULL,3)",(NOW,))
        c.execute("INSERT INTO cancellation_requests VALUES(71,'outbound',21,1,'Wrong document','rejected',?,'Already shipped',?,2,3)",(NOW,NOW))

# Metadata readiness uses real helper source; satisfy information-schema queries in the fixture bridge.
# Override the bridge at subprocess startup via a small persistent metadata database emulation.
# Replace the two metadata queries at query time, without replacing the application helper.
if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        path=Path(tmp)/'test.sqlite';fixture(path)
        # The query bridge creates the small metadata tables for each connection (see above bridge logic).
        data=run(path,'admin_officer',3,1,'search','Late page needle')
        assert data['count']==3 and [r['id'] for r in data['page']]==[121,122,123],data
        assert len(data['export'])==3 and data['params']==['Late page needle'],data
        data=run(path,'admin_officer',3,1,'search','100%')
        assert data['count']==3 and len(data['export'])==3,data
        data=run(path,'admin_officer',3,1,'search',"' OR 1=1 --")
        assert data['count']==0 and not data['export'],data
        supervisor=run(path,'warehouse_supervisor',2,1)
        titles='\n'.join(n['title'] for n in supervisor)
        for ref in ['REC-10','REQ-20','AUD-40','ADJ-50','INV-PROD-60','REQ-22','RET-30']: assert ref in titles,(ref,titles)
        assert 'REC-11' not in titles and 'Release awaiting approval — REQ-22' not in titles,titles
        admin=run(path,'admin',1,1)
        assert any('REC-11' in n['title'] for n in admin),admin
        officer=run(path,'admin_officer',3,1)
        titles='\n'.join(n['title'] for n in officer)
        assert 'awaiting approval — REQ-20' not in titles and 'Stock adjustment rejected — ADJ-51' in titles and 'Cancellation rejected — REQ-21' in titles and 'Proof of delivery required — REQ-21' in titles,titles
        other=run(path,'admin_officer',5,1);assert not other,other
        bulacan=run(path,'warehouse_supervisor',4,2);assert any('REC-11' in n['title'] for n in bulacan) and all('REC-10' not in n['title'] for n in bulacan),bulacan
        with connect(path) as c:
            c.execute("UPDATE outbounds SET status='dispatched' WHERE id=20")
            c.execute("INSERT INTO activity_log VALUES(101,2,'prechecked_release_approved_dispatched','outbound',20,'Approved by Supervisor',?)",(NOW,))
            c.execute("UPDATE product_intake_drafts SET status='needs_revision' WHERE id=60")
            c.execute("UPDATE product_intake_lines SET status='rejected' WHERE id=61")
            c.execute("INSERT INTO activity_log VALUES(102,2,'product_intake_final_approval','product_intake',60,'Line 61; decision reject; note mismatch',?)",(NOW,))
        officer=run(path,'admin_officer',3,1);titles='\n'.join(n['title'] for n in officer)
        assert 'Release approved and dispatched — REQ-20' in titles and 'Product line rejected' in titles and 'Product request requires revision' in titles,titles
        key=next(n['key'] for n in officer if 'Release approved and dispatched — REQ-20'==n['title'])
        with connect(path) as c:c.execute('INSERT INTO notification_reads VALUES(?,?,?)',(3,key,NOW))
        officer=run(path,'admin_officer',3,1);assert next(n for n in officer if n['key']==key)['read'] is True
        supervisor=run(path,'warehouse_supervisor',2,1);assert not any('Release awaiting approval — REQ-20'==n['title'] for n in supervisor),supervisor
        print('PASS: 336-row fixture, literal search beyond page 1, scoped exports, supervisor/admin routing, owner-only decisions, cancellation, product rejection, persistent read state and resolved task removal.')
