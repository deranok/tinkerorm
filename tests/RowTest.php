<?php declare(strict_types=1);
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
include_once('DBSetup.php');

final class RowTest extends TestCase {
  use SetupDB;
  
  protected function setUp(): void {
    $this->setupDB();
  }
  
  public function testExceptionRequiredField(): void {
    $this->db->construct_db();
    
    $this->expectException(Exception::class);
    $this->students->new_row([
      'dob' => new DateTime('2000-01-01'),
    ])->insert();
  }
  
  public function testInsertRow(): void {
    $this->db->construct_db();
    $insert_ids = $this->students->insert_rows($this->student_data);
    $this->assertSame($insert_ids[0], 1);
  }
  
  public function testGetRowById(): void {
    $this->db->construct_db();
    $insert_ids = $this->students->insert_rows($this->student_data, true);
    $student_a = $this->students->get_row_by_id(1);
    $this->assertSame($student_a->value_of('name'), 'Student A');
    $this->assertSame($student_a->value_of('takes_meal'), false);
  }
  
  public function testGetRowsByValues(): void {
    $this->db->construct_db();
    $insert_ids = $this->students->insert_rows($this->student_data, true);
    $students = $this->students->get_rows_by_values([
      'and', ['=', $this->students->find_col('name'), 'Student A'],
            ['=', $this->students->find_col('takes_meal'), false],
    ]);
    $student_a = $students[0];
    $this->assertSame($student_a->value_of('name'), 'Student A');
  }
  
  public function testGetRelatedRowFromRelation(): void {
    $this->db->construct_db();
    $this->students->insert_rows($this->student_data);
    $this->teachers->insert_rows($this->teacher_data);
    $this->student_teacher_relns->insert_rows($this->student_teacher_reln_data);
    $student_a = $this->students->get_row_by_id(1);
    $student_a_teachers = $student_a->get_relations_from($this->student_teacher_relns);
    $this->assertSame(($student_a_teachers[0])->value_of('name'), 'Teacher A');
  }
  
  public function testUpdateRow(): void {
    $this->db->construct_db();
    $this->teachers->insert_rows($this->teacher_data);

    $low_paid_teachers = $this->teachers->get_rows_by_values([
      '<', $this->teachers->find_col('salary'), 2500
    ]);

    foreach($low_paid_teachers as $low_paid_teacher) {
      $low_paid_teacher->set_value_of(['salary' => 2550]);
      $low_paid_teacher->insert();
    }
    
    $low_paid_teachers = $this->teachers->get_rows_by_values([
      '<', $this->teachers->find_col('salary'), 2500
    ]);
    
    $this->assertSame(count($low_paid_teachers), 0);
  }
  
  public function testDeleteRow(): void {
    $this->db->construct_db();
    $this->teachers->insert_rows($this->teacher_data);
    
    $all_teachers = $this->teachers->get_all_rows();
    $num_teachers_before_delete = count($all_teachers);
    
    $teacher_a = $this->teachers->get_row_by_id(1);
    $teacher_a->delete();
    
    $all_teachers = $this->teachers->get_all_rows();
    $num_teachers_after_delete = count($all_teachers);
    $this->assertSame($num_teachers_after_delete, $num_teachers_before_delete - 1);
  }
}
  
?>
