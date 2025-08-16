<?php
interface QueryBuilder {}
class Field {}

class Column {
  public $name;
  public $type = '';
  public $table;
  public $constraints;
  
  function __construct(string $column_name, string $column_type = 'STRING', array $column_constraints = []) {
    $this->name = $column_name;
    $this->type = $column_type;
    $this->constraints = $column_constraints;
  }
  
  function get_constraints() {
    $result = [];
    foreach($this->constraints as $constraint => $val) {
      $result[is_string($constraint) ? $constraint : $val] = $val;
    }
    return $result;
  }
}

class Table {
  public $columns = [];
  public $db;
  public $name;
  public $tables;
  
  function __construct(DB $db, string $name, ...$columns) {
    $this->name = $name == '' ? get_class($this) : $name ;
    $this->db = $db;
    $this->columns = $columns;
    foreach($this->columns as $col) {
      $col->table = $this;
    }
    $db->tables[] = $this;
  }
  
  function primary_key_column() {
    return $this->db->primary_key_column($this);
  }
  
  function col_type(string $colname) {
    foreach($this->columns as $col) {
      if($col->name == $colname) { return $col->type; }
    }
    throw new Exception("No such column {$colname} in table {$this->name}");
  }
  
  function find_col(string $colname) {
    foreach($this->columns as $col) {
      if($col->name == $colname) { return $col; }
    }
    if($colname == ($this->primary_key_column()->name)) {
      return $this->primary_key_column();
    }
    throw new Exception("No such column {$colname} in table {$this->name}");
  }
  
  function c(string $colname) {
    if(($colname) == ($this->primary_key_column()->name)) {
      return $this->name.'.'.$colname;
    }
    
    if($colname == '*') {
      return $this->name.'.'.$colname;
    }
    
    foreach($this->columns as $col) {
      if($col->name == $colname) { return $this->name.'.'.$col->name; }
    }
    throw new Exception("No such column {$colname} in table {$this->name}");
  }
  
  function column_names() {
    $column_names = [];
    foreach($this->columns as $col) {
      $column_names[] = $col->name;
    }
    return $column_names;
  }
  
  function new_row(array $column_vals) {
    return new Row($this, $column_vals);
  }
  
  function insert_rows(array $column_val_arrays) {
    $result = [];
    foreach($column_val_arrays as $column_vals) {
      $insert_id_r = $this->new_row($column_vals)->insert();
      $result[] = $insert_id_r[0];
    }
    return $result;
  }
  
  function insert_row(array $column_vals) {
    return $this->new_row($column_vals)->insert();
  }
  
  function get_row_by_id(int $id) {
    return $this->new_row([])->from_id($id);
  }
  
  function get_rows_by_values(array $column_predicates) {
    $q = $this->db->q_builder;
    $select_query = $this->db->new_query()->
      select([
        $this->c($this->primary_key_column()->name),
        $this->c('*')
      ])->
      from($this)->
      where($column_predicates);
    $s_query = $select_query->build_query();
    //~ var_dump($s_query);
    $ret = $this->db->exec_queries([$s_query]);
    $result = [];
    foreach($ret as $row_vals) {
      $result[] = new Row($this, $row_vals); 
    }
    return $result;
  }
  
  function get_all_rows() {
    return $this->get_rows_by_values(['=', 1, 1]);
  }
}

class Row {
  public $table;
  public $cache_id;
  public $pk_column;
  private $deleted;
  private $db;
  
  function __construct(Table $table, array $column_vals) {
    $this->table = $table;
    $this->db = $this->table->db;
    $this->pk_column = $this->table->primary_key_column();
    $this->cache_id = $this->db->row_cache->new_row($this, $column_vals);
  }
  
  function value_of(string $column_name) {
    if($this->deleted === true) {return [];}
    $column_vals = $this->db->row_cache->get_row($this);
    return $column_vals[$column_name];
  }
  
  function set_value_of(array $column_vals) {
    if($this->deleted === true) {return null;}
    $this->db->row_cache->update_column_vals($this, $column_vals);
  }
  
  function insert() {
    if($this->deleted === true) {return [];}
    // check if this row already has a pk_id, if so update instead
    if($this->db->row_cache->has_pk_id($this)) {
      return $this->update_by_pk();
    }
    
    $column_vals = $this->db->row_cache->get_row($this);
    
    $insert_query = $this->table->db->new_query()->
      insert_into($this->table)->
      values($column_vals)->
      build_query();
    $ret = $this->table->db->exec_queries([$insert_query], true);
    
    // insert the ret into the row cache
    $this->db->row_cache->set_pk_id($this, $ret[0]);
    return $ret;
  }
  
  function delete() {
    if($this->deleted === true) {return [];}
    if(!$this->db->row_cache->has_pk_id($this)) {
      $this->deleted = true;
      return;
    }
    
    $column_vals = $this->db->row_cache->get_row($this);
    $pk_value = array_key_exists($this->pk_column->name, $column_vals) ? 
      $column_vals[$this->pk_column->name] :
      null;
    
    if(is_null($pk_value)) {
      throw new Exception("This row does not have a primary key for deletion");
    }
    
    $delete_query = $this->table->db->new_query()->
      delete_from($this->table)->
      where(['=', $this->pk_column, $pk_value])->
      build_query();
    
    $ret = $this->table->db->exec_queries([$delete_query], true);
    // mark as deleted
    $this->deleted = true;
    return $ret;
  }
  
  function update_by_pk() {
    if($this->deleted === true) {return [];}
    $column_vals = $this->db->row_cache->get_row($this);
    
    $pk_column_val = null;
    $other_column_vals = [];
    foreach($column_vals as $column_name => $column_val) {
      if($column_name == $this->pk_column->name) {
        $pk_column_val = $column_val;
      } else {
        $other_column_vals[$column_name] = $column_val;
      }
    }
    
    if(is_null($pk_column_val)) {
      var_dump($column_vals, $this->table->db->cache->cache['teachers']);
      throw new Exception("Cannot update by id when there is no value for the primary key in the row");
    }
    
    //~ var_dump($this->table->primary_key_column());
    
    $update_query = $this->table->db->new_query()->
      update($this->table)->
      values($other_column_vals)->
      where(['=', $this->table->primary_key_column(), $pk_column_val]) ->
      build_query();
    
    $ret = $this->table->db->exec_queries([$update_query], true);
    return $ret;
  }
  
  function from_id($id) {
    $q = $this->table->db->q_builder;
    $select_query = $this->table->db->new_query()->
      select([
        $this->table->c($this->table->primary_key_column()->name),
        $this->table->c('*')
      ])->
      from($this->table)->
      where($q->weq($this->table->primary_key_column(), $id));
    $ret = $this->table->db->exec_queries([$select_query->build_query()]);

    $column_map = $select_query->column_map(array_keys($ret[0]));
    
    foreach($ret[0] as $colname => $val) {
      $coltable = $column_map[$colname]['table'];
      $ret[0][$colname] = $coltable->db->db_to_val(($coltable->find_col($colname))->type, $val);
    }
    
    $column_vals = $ret[0];
    //~ var_dump($column_vals);
    $this->db->row_cache->update_column_vals($this, $column_vals);
    return $this;
  }
  
  function get_relations_from($reln) {
    $pk_col = $this->table->primary_key_column();
    $reln_tables = [$reln->table_1, $reln->table_2];
    $other_table = 
      ($reln->table_1->name == $this->table->name) ? 
      $reln->table_2 : 
      $reln->table_1;
      
    $column_vals = $this->db->row_cache->get_row($this);
    
    $reln_query = $this->table->db->new_query()->
      select([
        $other_table->c($other_table->primary_key_column()->name),
        $other_table->c('*')
      ])->
      from($reln) ->
      left_join($this->table) ->
      left_join($other_table) ->
      where(['=', $pk_col, $column_vals[$pk_col->name]]);
    
    $reln_query_b = $reln_query->build_query();
    
    $ret = $this->table->db->exec_queries([$reln_query_b]);
    $result = [];
    foreach($ret as $r) {
      $result[] = $other_table->new_row($r);
    }
    return $result;
  }
}

class Relation {
  public $table;
  public $table_1;
  public $table_2;
  public $name;
  public $db;
  public $fk_prefix = 'fk_';
  public $fk_1;
  public $fk_2;
  public $columns;
  
  function __construct(DB $db, string $name, Table $table_1, Table $table_2, string $fk_1 = null, string $fk_2 = null) {
    $this->table_1 = $table_1;
    $this->table_2 = $table_2;
    $this->name = $name = '' ? get_class($this) : $name;
    $this->db = $db;
    $this->fk_1 = is_null($fk_1) ? ($this->fk_prefix . $this->table_1->name) : $fk_1 ;
    $this->fk_2 = is_null($fk_2) ? ($this->fk_prefix . $this->table_2->name) : $fk_2 ;
    $db->relations[] = $this;
  }
  
  function to_table(){
    $col_1 = new Column($this->fk_1, 'INTEGER', [
          "foreign_key" => [
            "table" => $this->table_1, 
            "column" => $this->table_1->primary_key_column()
          ]
        ]
      );
    $col_2 = new Column($this->fk_2, 'INTEGER', [
        "foreign_key" => [
          "table" => $this->table_2,
          "column" => $this->table_2->primary_key_column()
        ]
      ]);
    $this->table = new Table(
      $this->db,
      $this->name,
      $col_1,
      $col_2,
    );
    return $this->table;
  }
  
  function joint_col($table) {
    $joint_table = null;
    switch($table->name) {
      case($this->table_1->name):
        $joint_table = $this->table_1;
        break;
      case($this->table_2->name):
        $joint_table = $this->table_2;
        break;
      default:
        throw new Exception("Unrelated table {$table->name} to relation {$this->name}");
    }
    
    return [
      $joint_table->c($joint_table->primary_key_column()->name), 
      $this->name . '.' . $this->fk_prefix . $joint_table->name
    ];
  }
  
  function joint_colname($table) {
    return $this->fk_prefix . $table->name;
  }
  
  function column_names() {
   return $this->to_table()->column_names();
  }
  
  function insert_rows(array $reln_data) {
    //~ [$this->teachers, 1, $this->students, 1],
    //~ ['name' => 'Teacher A', 'salary' => 2000],
    $insert_values = [];
    foreach($reln_data as $reln_r) {
      $insert_values[] = [
        $this->joint_colname($reln_r[0]) => $reln_r[1],
        $this->joint_colname($reln_r[2]) => $reln_r[3],
      ];
    }
    
    return $this->table->insert_rows($insert_values);
  }
}

interface DBServiceProvider {
  function primary_key_column($table);
}

class DB {
  public $tables = [];
  public $cache;
  public $q_builder;
  public $service_provider;
  public $relations;
  public $row_cache;
  
  function __construct(DBCache $cache, QueryBuilder $q, DBServiceProvider $p) {
    $this->cache = $cache;
    $this->q_builder = $q;
    $this->service_provider = $p;
    $this->row_cache = $cache;
  }
  
  function construct_db() {
    $queries = [];
    foreach($this->tables as $table) {
      $this->q_builder->new_query()->
        create_table_if_not_exists($table)
      ;
      $queries[] = $this->q_builder->build_query();
    }
    
    foreach($this->relations as $relation) {
      $relation_table = $relation->to_table();
      $this->q_builder->new_query()->
        create_table_if_not_exists($relation_table);
      $queries[] = $this->q_builder->build_query();
    }
    
    try {
      $this->service_provider->exec_queries($queries, false);
    } catch(Exception $e) {
      throw $e;
    }
  }
  
  function new_query() {
    return $this->q_builder->new_query();
  }
  
  function exec_queries($queries, bool $ret_insert_ids = false) {
    return $this->service_provider->exec_queries($queries, $ret_insert_ids);
  }
  
  function primary_key_column(Table $table) {
    return $this->service_provider->primary_key_column($table);
  }
  
  function map_col_type(string $col_type) {
    return $this->service_provider->map_col_type($col_type);
  }
  
  function val_to_db($col_type, $val)  {
    return $this->service_provider->val_to_db($col_type, $val);
  }
  
  function db_to_val($col_type, $val)  {
    return $this->service_provider->db_to_val($col_type, $val);
  }
}

class SqliteServiceProvider implements DBServiceProvider {
  public $sqlite;
  function __construct(string $filename = ':memory:') {
    $this->sqlite = new SQLite3($filename);
  }
  
  function primary_key_column($table) {
    foreach($table->columns as $column) {
      foreach($column->constraints as $constraint) {
        if($constraint == 'primary_key') { return $column; }
      }
    }
    $ret = new Column("rowid");
    $ret->table = $table;
    return $ret;
  }
  
  function exec_queries(array $queries, bool $ret_insert_ids) {
    $results = [];
    $insert_ids = [];
    $this->sqlite->enableExceptions(true);
    $this->sqlite->query('BEGIN TRANSACTION');
    foreach($queries as $query) {
      $stmt = $this->sqlite->prepare($query['query']);
      if($stmt === false) {
        throw new Exception("Failed to prepare query: {$query['query']}");
      }

      $type_mappings = [
        "INTEGER" => SQLITE3_INTEGER,
        "REAL" => SQLITE3_FLOAT,
        "TEXT" => SQLITE3_TEXT,
        -1 => SQLITE3_BLOB,
        -2 => SQLITE3_NULL,
      ];
      
      foreach($query['params'] as $idx => $param) {
        $res = $stmt->bindValue($idx + 1, $param['value'], $type_mappings[$param['type']]);
        if($res === false) {
          $this->sqlite->query('ROLLBACK TRANSACTION');
          throw new Exception($this->sqlite->lastErrorMsg());
        }
      }
      
      $res = $stmt->execute();
      
      if($res === false) {
        $this->sqlite->query('ROLLBACK TRANSACTION');
        throw new Exception($this->sqlite->lastErrorMsg());
      }
      
      if($ret_insert_ids === true) {
        $results[] = $this->sqlite->lastInsertRowID();
      } else {
        while($r = $res->fetchArray(SQLITE3_ASSOC)) {
          $results[] = $r;
        }
      }
    }
    
    $this->sqlite->query('COMMIT TRANSACTION');
    return $results;
  }
  
  function map_col_type(string $col_type) { 
    // from orm column types to sqlite3 column types
    switch($col_type) {
      case 'DATE':
        return "TEXT"; break;
      case("BOOLEAN"):
        return "INTEGER"; break;
      case("INTEGER"):
        return "INTEGER"; break;
      case("FLOAT"):
        return "REAL"; break;
      case("STRING"):
        return "TEXT"; break;
      default:
        throw new Exception("Unknown column type: $col_type");
    }
  }
  
  function val_to_db($col_type, $val) {
    switch($col_type) {
      case 'DATE':
        return $val->format(DateTime::ISO8601); break;
      case 'BOOLEAN':
        return $val ? 1 : 0;
      default:
        return $val;
    }
  }
  
  function db_to_val($col_type, $val) {
    switch($col_type) {
      case 'DATE':
        return new DateTime($val);
      case 'BOOLEAN':
        return ($val == 1) ? true : false;
      default:
        return $val;
    }
  }
}

#[\AllowDynamicProperties]
class SqliteQueryBuilder implements QueryBuilder {
  public $left_join_tables = [];
  public $where_clause = [];
  
  public function new_query() {
    $this->query_type = null;
    $this->query_params = [];
    $this->left_join_tables = [];
    return $this;
  }
  
  public function build_query() {
    $this->query_string = $this->resolve_query_clause($this->query_type);
    if(isset($this->result)) return $this->result;
    return (['query' => $this->query_string, 'params' => $this->query_params]);
  }
  
  public function insert_into($table){
    $this->query_type = 'insert_into';
    $this->table = $table;
    return $this;
  }
  
  public function update($table) {
    $this->query_type = 'update';
    $this->table = $table;
    return $this;
  }
  
  public function delete_from($table) {
    $this->query_type = 'delete_from';
    $this->table = $table;
    return $this;
  }
  
  public function insert_multiple_into($table) {
    $this->query_type = 'insert_multiple_into';
    $this->table = $table;
    return $this;
  }
  
  public function insert_multiple_relations($relation) {
    $this->query_type = 'insert_multiple_relations';
    $this->relation = $relation;
    return $this;
  }
  
  public function relation_values($values) {
    $this->relation_values = $values;
    return $this;
  }
  
  public function values($values) {
    $this->values = $values; 
    return $this;
  }
  
  public function where(array $where_clause) {
    $this->where_clause = $where_clause;
    return $this;
  }
  
  public function weq($val_1, $val_2) {
    return ['=', $val_1, $val_2];
  }
  
  public function create_table_if_not_exists($table) {
    $this->query_type = 'create_table_if_not_exists';
    $this->table = $table;
    return $this;
  }
  
  public function select(array $col_list) {
    $this->query_type = 'select';
    $this->select_col_list = [];
    foreach($col_list as $col){
      if(is_string($col)) {
        $this->select_col_list[] = ["name" => $col, "alias" => null];
      }
      if(is_array($col)) {
        if(!array_key_exists(1, $col)) {throw new Exception("You must provide an alias or use a raw string instead");}
        $this->select_col_list[] = ['name' => $col[0], 'alias' => $col[1]];
      }
    }
    return $this;
  }
  
  public function column_map(array $column_names) {
    $mapping = [];
    
    $col_aliases = [];
    
    foreach($this->select_col_list as $c) {
      if(is_null($c['alias'])) { continue; }
      $col_aliases[$c['alias']] = $c['name'];
    }
    
    foreach($column_names as $column_name) {
      $is_alias = array_key_exists($column_name, $col_aliases);
      if($is_alias) {
        $mapping[$column_name] = ['name' => $col_aliases[$column_name], 'table' => null];
      } else {
        $mapping[$column_name] = ['name' => $column_name, 'table' => null];
      }
    }
    
    $possible_tables = [
      $this->table, ...$this->left_join_tables
    ];
    
    // try to use the specified name to find the table
    foreach($mapping as $column_name => $value) {
      if(!is_null($value['table'])) { continue; }
      if(strstr($value['name'], ".")) {
        $parts = explode(".", $value['name']);
        $table_name = $parts[0];
        foreach($possible_tables as $table) {
          if($table->name == $table_name) {
            $value['table'] = $table;
            $mapping[$column_name] = $value;
            break;
          }
        }
      }
    }
    
    // try to use the table that contains the column
    foreach($mapping as $column_name => $value) {
      if(!is_null($value['table'])) { continue; }
      
      foreach($possible_tables as $table) {
        if(in_array($column_name, $table->column_names())) {
          $value['table'] = $table;
          $mapping[$column_name] = $value;
        }
      }
    }
    
    // try set the primary key column
    foreach($mapping as $column_name => $value) {
      if(!is_null($value['table'])) { continue; }
      
      if($column_name == ($this->table->primary_key_column()->name)) {
        $value['table'] = $table;
        $mapping[$column_name] = $value;
      }
    }

    return $mapping;
  }
  
  public function left_join($table) {
    $this->left_join_tables[] = $table;
    return $this;
  }
  
  public function from($table) {
    $this->table = $table;
    return $this;
  }
  
  private function resolve_query_clause($clause) {
    switch($clause) {
      case 'create_table_if_not_exists':
        return 
          'CREATE TABLE IF NOT EXISTS '. $this->resolve_query_clause('tablename') . 
          '('. $this->resolve_query_clause('column_defs') . ')'
        ;
        break;
      case 'tablename':
        return $this->table->name;
        break;
      case 'column_defs':
        $column_defs = [];
        foreach($this->table->columns as $col) {
          $this->col = $col;
          $column_defs[] = $this->resolve_query_clause('column_def');
        }
        return implode(", ", $column_defs);
        break;
      case 'column_def':
        $resolved_col_type = $this->resolve_query_clause('column_type');
        $resolved_col_constraints = $this->resolve_query_clause('column_constraints');
        return 
          $this->resolve_query_clause('column_name') . ($resolved_col_type == "" ? "" : " ") .
          $resolved_col_type . ($resolved_col_constraints == "" ? "" : " ") .
          $resolved_col_constraints;
        break;
      case 'column_name':
        return  
          isset($this->col->name) ? 
          $this->col->name : 
          get_class($this->col) ;
        break;
      case 'column_type':
        if($this->col->name == (($this->table->primary_key_column())->name)) { return 'INTEGER'; }
        return $this->table->db->map_col_type($this->col->type);
        break;
      case 'column_constraints':
        $constraint_defs = [];
        foreach($this->col->constraints as $constraint => $val) {
          $this->constraint = is_string($constraint) ? $constraint : $val ;
          $this->constraint_opts = $val;
          $constraint_defs[] = $this->resolve_query_clause('column_constraint');
        }
        return implode(", ", $constraint_defs);
        break;
      case 'column_constraint':
        switch($this->constraint) {
          case 'primary_key': 
            return 'PRIMARY KEY ASC AUTOINCREMENT'; break;
          case 'foreign_key':
            return "REFERENCES " . ($this->constraint_opts['table'])->name . "(". 
              ($this->constraint_opts['column'])->name .
            ")" ; 
            break;
          case 'required':
            return 'NOT NULL';
            break;
          case 'default':
            return 'DEFAULT ' . $this->table->db->val_to_db($this->col->type, $this->constraint_opts);
            break;
          default:
            throw new Exception("Unknown constraint {$this->constraint}");
        }
        break;
      case 'insert_multiple_into':
        $this->result = [];
        $temp_values = $this->values;
        foreach($temp_values as $values) {
          $this->values = $values;
          $this->query_string = ''; $this->query_params = [];
          $this->query_string = $this->resolve_query_clause('insert_into');
          $this->result[] = ['query' => $this->query_string, 'params' => $this->query_params];
        }
        break;
      case 'insert_multiple_relations':
        $this->result = [];
        foreach($this->relation_values as $value) {
          $this->relation_value = $value;
          $this->query_string = ''; $this->query_params = [];
          $this->query_string = $this->resolve_query_clause('insert_relation');
          $this->result[] = ['query' => $this->query_string, 'params' => $this->query_params];
        }
        break;
      case 'insert_relation':
        return 
          "INSERT INTO " . $this->relation->name .
          "(". $this->resolve_query_clause('relation_column_names') .")".
          " VALUES(". $this->resolve_query_clause('relation_values') .")";
        break;
      case 'relation_column_names':
        $column_names = [($this->relation_value[0])->name, ($this->relation_value[2])->name];
        return implode(", ", $column_names);
        break;
      case 'relation_values':
        $this->query_params[] = $this->relation_value[1];
        $this->query_params[] = $this->relation_value[3];
        return "?, ?";
        break;
      case 'insert_into':
        foreach($this->values as $colname => $colvalue) {
          $this->values[$colname] = $this->table->db->val_to_db($this->table->col_type($colname), $colvalue);
        }
        return
          "INSERT INTO " . $this->table->name . 
          "(". $this->resolve_query_clause('insert_column_names') .") " .
          "VALUES(". $this->resolve_query_clause('insert_column_values') .")";
        break;
      case 'insert_column_names':
        $column_names = [];
        foreach($this->values as $colname => $colvalue) {
          $column_names[] = $colname;
        }
        return implode(", ", $column_names);  
        break;
      case 'insert_column_values':
        $column_values = [];
        foreach($this->values as $colname => $colvalue) {
          $this->col = $this->table->find_col($colname);
          $column_values[] = '?';
          $this->query_params[] = [
            'value' => $colvalue, 
            'type' => $this->resolve_query_clause('column_type')
          ];
        }
        return implode(", ", $column_values);
        break;
      case 'update':
        return 
          "UPDATE " . $this->table->name . 
          " SET " . $this->resolve_query_clause('update_column_names') . 
          (count($this->where_clause) ? (" WHERE " . $this->resolve_query_clause("where")) : "");
        break;
      case 'delete_from':
        return 
          "DELETE FROM " . $this->table->name .
          (count($this->where_clause) ? (" WHERE " . $this->resolve_query_clause("where")) : "");
        break;
      case 'update_column_names':
        $column_names = [];
        foreach($this->values as $colname => $colvalue) {
          $this->col = $this->table->find_col($colname);
          $column_values[] = "{$colname} = ?";
          $this->query_params[] = [
            'value' => $colvalue, 
            'type' => $this->resolve_query_clause('column_type')
          ]; 
        }
        return implode(", ", $column_values);
        break;
      case 'select':
        $lj_clause = count($this->left_join_tables) ? $this->resolve_query_clause("left_joins") : "";
        return 
          "SELECT " . $this->resolve_query_clause("select_columns") .
          " FROM " . $this->resolve_query_clause("select_from_table") . 
          (($lj_clause == "") ? "" : (" " . $lj_clause)) .
          (count($this->where_clause) ? (" WHERE " . $this->resolve_query_clause("where")) : "");
        break;
      case 'left_joins':
        $left_join_clauses = [];
        foreach($this->left_join_tables as $lj_table) {
          $this->left_join_table = $lj_table;
          $left_join_clauses[] = $this->resolve_query_clause("left_join");
        };
        return implode(" ", $left_join_clauses);
        break;
      case 'left_join':
        $joint_cols = $this->table->joint_col($this->left_join_table);
        return 
          "LEFT JOIN " . $this->left_join_table->name . " ON " . 
          $joint_cols[0] . " = " . $joint_cols[1];
        break;
      case 'select_columns':
        $column_names = [];
        foreach($this->select_col_list as $col) {
          is_null($col['alias']) ? 
          $column_names[] = $col['name'] :
          $column_names[] = $col['name'] . " AS ". $col['alias'] ;
        }
        return implode(", ", $column_names);  
        break; 
      case 'select_from_table':
        return $this->table->name;
        break;
      case 'where':
        if(is_string($this->where_clause)) {
          $this->query_params[] = ['value' => $this->where_clause, 'type' => "TEXT"];  
          return '?';
        }
        
        if(is_integer($this->where_clause)) {
          $this->query_params[] = ['value' => $this->where_clause, 'type' => "INTEGER"];  
          return '?';
        }
        
        if(is_bool($this->where_clause)) {
          $this->query_params[] = [
            'value' => $this->table->db->val_to_db('BOOLEAN', $this->where_clause), 
            'type' => $this->table->db->map_col_type("BOOLEAN")];
          return '?';
        }
        
        if(is_object($this->where_clause) && is_a($this->where_clause, 'Column')) {
          return $this->where_clause->table->c($this->where_clause->name);
        }
        
        // handle array of [operator, operand_1, operand_2]
        if(is_array($this->where_clause) && (count($this->where_clause) == 3)) {
          $up_where_clause = $this->where_clause;
          
          $this->where_clause = $up_where_clause[1];
          $operand_1 = $this->resolve_query_clause('where');
          
          $this->where_clause = $up_where_clause[2];
          $operand_2 = $this->resolve_query_clause('where');
          $this->where_clause = $up_where_clause;
          switch($this->where_clause[0]){
            case '<':
              $resolution = "$operand_1 < $operand_2";
              break;
            case '=':
              $resolution = "$operand_1 = $operand_2";
              break;
            case 'or':
              $resolution = "$operand_1 OR $operand_2";
              break;
            case 'and':
              $resolution = "$operand_1 AND $operand_2";
              break;
            default:
              throw new Exception("Encountered unknown operator: {$this->where_clause[0]}");
            break;
          }
          return $resolution;
        }
        break;
      default:
        throw new Exception("No such clause $clause");
    }
  }
}

class DBCache{
  public $cache = [];
  
  public function new_row(Row $row, array $column_vals) {
    $table_name = $row->table->name;
    $primary_key_column = $row->pk_column->name;
    
    $pk_val = array_key_exists($primary_key_column, $column_vals) ? 
      $column_vals[$primary_key_column] : null;
    
    if(!array_key_exists($table_name, $this->cache)) {
      $this->cache[$table_name] = [
        'inner_counter' => -1, // only used when there is no db assigned id 
        'outer_counter' => 1, 
        'rows' => [],
        'pk_map' => []];
    }
    
    // check if row already exists in the cache
    $existing_pks = $this->cache[$row->table->name]['pk_map'];
    
    foreach($existing_pks as $cache_id => $pk_id) {
      if(is_null($pk_id)) {continue;}
      if($pk_id === $pk_val) { return $cache_id; }
    } 
    
    //~ if((count($this->cache[$table_name]['pk_map']) == 2) && ($table_name == 'teachers')) {
      //~ var_dump($column_vals);
      //~ throw new Exception('trace');
    //~ }
    
    $outer_counter = $this->cache[$table_name]['outer_counter']++;
    $this->cache[$table_name]['rows'][$outer_counter] = $column_vals;
    
    $pk_value = array_key_exists($row->pk_column->name, $column_vals) ? 
      $column_vals[$row->pk_column->name] :
      null;
    $this->cache[$table_name]['pk_map'][$outer_counter] = $pk_value;
    
    return($outer_counter);
  }
  
  public function has_pk_id(Row $row) {
    return is_null($this->cache[$row->table->name]['pk_map'][$row->cache_id]) ?
      false : true;
  }
  
  public function get_row(Row $row){
    if(!array_key_exists($row->cache_id, $this->cache[$row->table->name]['rows'])) {
      return [];
    }
    return $this->cache[$row->table->name]['rows'][$row->cache_id];
  }
  
  public function set_pk_id(Row $row, int $pk_id) {
    if(!array_key_exists($row->cache_id, $this->cache[$row->table->name]['pk_map'])) {
      throw new Exception("Row {$pk_id} from table {$row->table->name} not found in cache.");
    }
    
    $this->cache[$row->table->name]['rows'][$row->cache_id][$row->pk_column->name] = $pk_id;
    $this->cache[$row->table->name]['pk_map'][$row->cache_id] = $pk_id;
  }
  
  public function update_column_vals(Row $row, array $column_vals) {
    if(!isset($row->cache_id)) {
      throw new Exception("Cannot update cache without cache id");
    }
    
    $pk_value = array_key_exists($row->pk_column->name, $column_vals) ? 
      $column_vals[$row->pk_column->name] :
      null;
    
    // check if row already exists in the cache
    $existing_pks = $this->cache[$row->table->name]['pk_map'];
    
    foreach($existing_pks as $cache_id => $pk_id) {
      if(is_null($pk_id)) {continue;}
      if($pk_id === $pk_value) { $row->cache_id = $cache_id; }
    } 
    
    if(!array_key_exists($row->cache_id, $this->cache[$row->table->name]['rows'])) {
      $this->cache[$row->table->name]['rows'][$row->cache_id] = [];
    }
    
    foreach($column_vals as $column_name => $column_val) {
      $this->cache[$row->table->name]['rows'][$row->cache_id][$column_name] = $column_val;
    }
    
    if(is_null($this->cache[$row->table->name]['pk_map'][$row->cache_id])) {
      $this->cache[$row->table->name]['pk_map'][$row->cache_id] = $pk_value;
    }
  }
}
?>
