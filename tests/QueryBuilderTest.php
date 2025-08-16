<?php declare(strict_types=1);
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
include_once('DBSetup.php');

final class QueryBuilderTest extends TestCase {
  use SetupDB;
  
  protected function setUp(): void {
    $this->setupDB();
  }
  
  public function testCreateTableIfNotExists(): void {
    $query_output = 
      $this->db->q_builder->new_query()->
      create_table_if_not_exists($this->students)->
      build_query();
    
    $this->assertSame(
      $query_output['query'],
      'CREATE TABLE IF NOT EXISTS students(student_id INTEGER PRIMARY KEY ASC AUTOINCREMENT, name TEXT NOT NULL, takes_meal INTEGER DEFAULT 0, takes_bus INTEGER DEFAULT 1, dob TEXT)'
    );
    
    $query_output = $this->db->q_builder->new_query()->create_table_if_not_exists($this->teachers)->build_query();
    $this->assertSame(
      $query_output['query'],
      'CREATE TABLE IF NOT EXISTS teachers(name TEXT, salary REAL)'
    );
  }
  
  public function testCreateRelation(): void {
    $student_teacher_relns = new Relation($this->db, "student_teachers", $this->students, $this->teachers);
    $relation_table = $this->student_teacher_relns->to_table();
    $query_output = $this->db->q_builder->new_query()->
        create_table_if_not_exists($relation_table)->build_query();
    $this->assertSame(
      $query_output['query'], 
      'CREATE TABLE IF NOT EXISTS student_teachers(fk_students INTEGER REFERENCES students(student_id), fk_teachers INTEGER REFERENCES teachers(rowid))'
    );
  }
  
  public function testInsertMultipleInto(): void {
    $query_output = $this->db->new_query()->
      insert_multiple_into($this->students)->
      values($this->student_data)->build_query();
    $this->assertSame(
      $query_output[0]['query'], 
      'INSERT INTO students(name, dob) VALUES(?, ?)'
    );
    $this->assertSame(
      $query_output[0]['params'], 
      [
        0 => [
          'value' => 'Student A',
          'type' => 'TEXT',
        ], 
        1 => [
          'value' => '2004-01-01T00:00:00+0000',
          'type' => 'TEXT',
        ],
      ]
    );
    
    $query_output = $this->db->new_query()->
      insert_multiple_into($this->teachers)->
      values($this->teacher_data)->build_query();
    
    $this->assertSame(
      $query_output[0]['query'], 
      'INSERT INTO teachers(name, salary) VALUES(?, ?)'
    );
    
    $this->assertSame(
      $query_output[0]['params'],
      [
        0 => [
          'value' => 'Teacher A',
          'type' => 'TEXT',
        ],
        1 => [
          'value' => 2000,
          'type' => 'REAL'
        ],
      ],
    );
  }

  public function testInsertMultipleRelations(): void {
    $query_output = $this->db->new_query()->
      insert_multiple_relations($this->student_teacher_relns)->
      relation_values($this->student_teacher_reln_data)->build_query();
    
    $this->assertSame(
      $query_output[0]['query'], 
      'INSERT INTO student_teachers(teachers, students) VALUES(?, ?)'
    );
    
    $this->assertSame(
      $query_output[0]['params'],
      [
        0 => 1,
        1 => 1,
      ]
    );
  }
  
  public function testSelect(): void {
    $query_output = $this->db->new_query()->
      select([
        "rowid",
        ['takes_meal', 'meal_subscriber'],
        [$this->students->c("name"), 'student_name'],
        [$this->students->c("dob"), 'student_dob'] 
      ])->
      from($this->students) -> build_query();
    
    $this->assertSame(
      $query_output['query'], 
      'SELECT rowid, takes_meal AS meal_subscriber, students.name AS student_name, students.dob AS student_dob FROM students'
    );
    
    $query_output = $this->db->new_query()->
      select(['rowid', '*'])->
      from($this->teachers) ->
      build_query();
    
    $this->assertSame(
      $query_output['query'], 'SELECT rowid, * FROM teachers'
    );
  }
  
  public function testSelectWithLeftJoin(): void {
    $query = $this->db->new_query()->
      select([
        [$this->students->c('name'), 'student_name'],
        [$this->teachers->c('name'), 'teacher_name']
      ])->
      from($this->student_teacher_relns) ->
      left_join($this->students) ->
      left_join($this->teachers);
    
    $query_output = $query->build_query();
    
    $this->assertSame (
      $query_output['query'], 
      'SELECT students.name AS student_name, teachers.name AS teacher_name FROM student_teachers LEFT JOIN students ON students.student_id = student_teachers.fk_students LEFT JOIN teachers ON teachers.rowid = student_teachers.fk_teachers'
    );
    
    $output_columns = [
      'student_name', 'teacher_name', 'salary', 'dob',
    ];
    
    $query_columns = $query->column_map($output_columns);
    
    foreach($query_columns as $k => $v) {
      $query_columns[$k] = [$v['name'], ($v['table'])->name];
    }
    
    $this->assertSame(
      $query_columns, [
        'student_name' => ['students.name', 'students'],
        'teacher_name' => ['teachers.name', 'teachers'],
        'salary' => ['salary', 'teachers'],
        'dob' => ['dob', 'students'],
      ]
    );
  }
}
